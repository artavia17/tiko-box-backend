<?php

namespace App\Services;

use App\Models\Package;
use App\Models\Prealert;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Convierte en paquete la prealerta cuya caja ya llegó a Miami.
 *
 * Hasta ahora el almacén tenía que enterarse solo de que una caja llegó y
 * registrarla a mano. Esto pregunta por cada prealerta pendiente y, apenas
 * el almacén de Miami confirma la llegada, crea el paquete y deja de
 * tratarla como prealerta. El paquete nace sin peso ni monto porque nadie
 * lo ha abierto todavía: eso lo completa el almacén después.
 */
class ArrivalSync
{
    public function __construct(
        private MiamiWarehouse $warehouse,
        private PackageTracker $tracker,
    ) {}

    /**
     * Consulta las prealertas pendientes y registra las que ya llegaron.
     *
     * @return array{revisadas: int, llegaron: int}
     */
    public function run(): array
    {
        $pending = Prealert::with('user')
            ->where('status', 'pendiente')
            // Las más viejas primero: son las que llevan más tiempo
            // esperando y las que más probablemente ya llegaron.
            ->oldest()
            ->limit((int) config('tikabox.logistics.batch'))
            ->get();

        $arrived = 0;

        foreach ($pending as $prealert) {
            $moment = $this->warehouse->arrivedAt($prealert->tracking_number);

            if ($moment === null) {
                continue;
            }

            if ($this->register($prealert, $moment)) {
                $arrived++;
            }
        }

        return ['revisadas' => $pending->count(), 'llegaron' => $arrived];
    }

    /**
     * Crea el paquete sin procesar y cierra la prealerta.
     *
     * Devuelve false si no había nada que hacer, que pasa cuando el almacén
     * ya lo había registrado a mano antes de que corriera el reloj.
     */
    public function register(Prealert $prealert, Carbon $arrivedAt, ?User $actor = null): bool
    {
        $customer = $prealert->user;

        if (! $customer) {
            return false;
        }

        $existing = Package::where('user_id', $customer->id)
            ->where('tracking_number', $prealert->tracking_number)
            ->exists();

        if ($existing) {
            // Alguien se adelantó: la prealerta igual deja de estar
            // pendiente, porque la caja ya está registrada.
            $prealert->update(['status' => 'recibido']);

            return false;
        }

        $package = DB::transaction(function () use ($prealert, $customer, $arrivedAt, $actor) {
            $package = $this->create($customer, $prealert->tracking_number, $arrivedAt, $actor, $prealert);

            // Ya no es algo que se espera: es algo que está allá.
            $prealert->update(['status' => 'recibido']);
            $prealert->consolidation?->activateOnFirstArrival();

            return $package;
        });

        $this->announce($package, $actor);

        return true;
    }

    /**
     * Una caja que llegó sin que nadie la hubiera anunciado.
     *
     * Pasa seguido: el cliente compra, se le olvida prealertar y la caja
     * aparece igual en Miami. El almacén la anota con el cliente que haya
     * buscado a mano.
     */
    public function registerWithoutPrealert(
        User $customer,
        string $tracking,
        Carbon $arrivedAt,
        ?User $actor = null,
    ): Package {
        $package = $this->create($customer, $tracking, $arrivedAt, $actor);

        $this->announce($package, $actor);

        return $package;
    }

    /** El paquete recién llegado: existe, pero todavía no es una venta. */
    private function create(
        User $customer,
        string $tracking,
        Carbon $arrivedAt,
        ?User $actor,
        ?Prealert $prealert = null,
    ): Package {
        return Package::create([
            'user_id' => $customer->id,
            'registered_by' => $actor?->id,
            'prealert_id' => $prealert?->id,
            'tracking_number' => $tracking,
            'courier' => $prealert?->courier,
            // Sin peso no hay monto: el paquete existe para que el cliente
            // sepa que llegó, no para cobrarle todavía.
            'weight_lb' => 0,
            'price_per_pound' => (float) config('tikabox.price_per_pound'),
            'total' => 0,
            'exchange_rate' => (float) config('tikabox.exchange_rate'),
            'status' => 'recibido',
            // La fecha es la que da el almacén, no la de la corrida: el
            // reloj pasa cada hora y la caja pudo llegar mucho antes.
            'received_at' => $arrivedAt,
            'processed_at' => null,
        ]);
    }

    /**
     * El aviso al cliente, fuera de la transacción.
     *
     * El correo es lento y puede fallar, y no hay motivo para tener la tabla
     * trabada mientras tanto. Se avisa aunque todavía no sepamos el peso:
     * saber que la compra ya está en Miami es justo lo que el cliente espera.
     */
    private function announce(Package $package, ?User $actor): void
    {
        $this->tracker->record($package->load('user'), $actor);
    }
}
