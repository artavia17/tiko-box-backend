<?php

namespace App\Http\Controllers\Api\Staff;

use App\Http\Controllers\Controller;
use App\Models\Package;
use App\Models\Prealert;
use App\Models\Setting;
use App\Models\User;
use App\Services\ArrivalSync;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Paquetes que llegaron a Miami pero que nadie ha pesado.
 *
 * El reloj los crea solo a partir de las prealertas. Esto es para lo que el
 * reloj no alcanza: la caja que llegó sin que el cliente la prealertara, o
 * la que el almacén ve en el sistema de Miami antes de que pase la hora.
 */
class ArrivalController extends Controller
{
    /**
     * Qué sabemos de un rastreo antes de pedir más datos.
     *
     * La pantalla pregunta primero y arma el formulario con lo que vuelva:
     * si el rastreo ya está prealertado, el cliente sale solo y no hay nada
     * más que escribir. Si no, hay que buscarlo a mano.
     */
    public function lookup(Request $request): JsonResponse
    {
        $data = $request->validate([
            'tracking_number' => ['required', 'string', 'max:60'],
        ]);

        $tracking = $this->normalize($data['tracking_number']);

        $package = Package::with('user')->where('tracking_number', $tracking)->first();
        $prealert = Prealert::with('user')->where('tracking_number', $tracking)->first();

        return response()->json([
            'data' => [
                'tracking_number' => $tracking,
                // Ya registrado: la pantalla avisa en vez de dejar crear un
                // duplicado, y si está sin procesar ofrece completarlo.
                'package' => $package ? [
                    'id' => $package->id,
                    'processed' => $package->processed_at !== null,
                    'status' => $package->status,
                    'received_at' => $package->received_at?->toDateTimeString(),
                    'customer' => $this->customer($package->user),
                ] : null,
                'prealert' => $prealert ? [
                    'id' => $prealert->id,
                    'status' => $prealert->status,
                    'courier' => $prealert->courier,
                    'customer' => $this->customer($prealert->user),
                ] : null,
            ],
        ]);
    }

    /**
     * Marca a mano que una caja ya llegó a Miami.
     *
     * El cliente sale de la prealerta cuando existe; cuando no, hay que
     * decir de quién es, igual que al registrar un paquete.
     */
    public function store(Request $request, ArrivalSync $sync): JsonResponse
    {
        $data = $request->validate([
            'tracking_number' => ['required', 'string', 'max:60'],
            'customer_id' => ['nullable', 'integer'],
            // Si el almacén sabe de qué día es. Sin esto, es de ahora.
            'arrived_at' => ['nullable', 'date', 'before_or_equal:now'],
        ], [
            'arrived_at.before_or_equal' => 'Una caja no puede haber llegado en el futuro.',
        ]);

        $tracking = $this->normalize($data['tracking_number']);
        $arrivedAt = isset($data['arrived_at']) ? Carbon::parse($data['arrived_at']) : Carbon::now();

        // Sin filtrar por estado: si la prealerta ya se cerró pero la caja
        // no quedó registrada, hay que poder anotarla igual. Y el mismo
        // rastreo puede estar prealertado por dos clientes distintos, así
        // que cuando se eligió uno en pantalla, manda ese.
        $chosen = (int) ($data['customer_id'] ?? 0);

        $prealert = Prealert::with('user')
            ->where('tracking_number', $tracking)
            ->when($chosen, fn ($query) => $query->orderByRaw('user_id = ? desc', [$chosen]))
            ->first();

        // La prealerta manda sobre lo que venga en la petición: el dueño de
        // la caja es quien la anunció, no lo que se haya elegido en pantalla.
        $customer = $prealert?->user ?? User::customers()->find($chosen);

        if (! $customer) {
            throw ValidationException::withMessages([
                'customer_id' => 'Ese rastreo no está prealertado, así que hay que decir de quién es la caja.',
            ]);
        }

        if (Package::where('user_id', $customer->id)->where('tracking_number', $tracking)->exists()) {
            throw ValidationException::withMessages([
                'tracking_number' => 'Ese paquete ya está registrado para este cliente.',
            ]);
        }

        // Con prealerta se reusa el mismo camino que el reloj, para que una
        // caja quede igual sin importar quién la haya marcado.
        if ($prealert) {
            $sync->register($prealert, $arrivedAt, $request->user());
        } else {
            $sync->registerWithoutPrealert($customer, $tracking, $arrivedAt, $request->user());
        }

        return response()->json(['message' => 'Anotamos que el paquete ya llegó a Miami.'], 201);
    }

    /**
     * Correr la consulta al almacén ahora, sin esperar al reloj.
     *
     * Apagada la consulta automática, esto tampoco corre: el interruptor
     * apaga la conexión con 305 entera, no solo el reloj. Lo que queda es
     * anotar las llegadas a mano en esta misma pantalla, que no sale a
     * preguntarle nada a nadie.
     */
    public function sync(ArrivalSync $sync): JsonResponse
    {
        if (! Setting::enabled('logistics_sync_enabled')) {
            throw ValidationException::withMessages([
                'sync' => 'La consulta al almacén de Miami está desactivada. Activala para poder consultar.',
            ]);
        }

        return response()->json(['data' => $sync->run()]);
    }

    private function normalize(string $tracking): string
    {
        return strtoupper(trim($tracking));
    }

    /** @return array<string, mixed>|null */
    private function customer(?User $user): ?array
    {
        return $user ? [
            'id' => $user->id,
            'full_name' => $user->fullName(),
            'locker_code' => $user->locker_code,
            'email' => $user->email,
            'phone' => $user->phone,
        ] : null;
    }
}
