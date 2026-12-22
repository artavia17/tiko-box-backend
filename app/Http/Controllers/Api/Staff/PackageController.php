<?php

namespace App\Http\Controllers\Api\Staff;

use App\Http\Controllers\Api\PaymentReportController;
use App\Http\Controllers\Controller;
use App\Models\CatalogOption;
use App\Models\Package;
use App\Models\PackagePhoto;
use App\Models\Prealert;
use App\Models\User;
use App\Services\PackageTracker;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\File;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Registro y seguimiento de paquetes desde el almacén. */
class PackageController extends Controller
{
    /** El cliente y su dirección: sin ella no se puede entregar el paquete. */
    private const CUSTOMER_RELATIONS = [
        'user',
        'photos',
        'paymentReports',
        'events.createdBy',
        'priceAdjustedBy',
        'user.defaultShippingAddress.province',
        'user.defaultShippingAddress.canton',
        'user.defaultShippingAddress.district',
    ];

    public function index(Request $request): JsonResponse
    {
        // Lo que acota a qué paquetes se está mirando, sin el estado: lo
        // comparten la lista y el contador de la papelera, para que el número
        // del chip hable de los mismos paquetes que la búsqueda.
        $scoped = fn () => Package::query()
            // El casillero es el mismo para todos, así que no sirve para
            // buscar: se identifica al cliente por sus datos.
            ->when($request->query('search'), function ($query, string $search) {
                $query->where(function ($q) use ($search) {
                    $q->where('tracking_number', 'like', "%{$search}%")
                        // El número del proveedor: a veces es el único dato
                        // que trae quien pregunta por un paquete.
                        ->orWhere('request_number', 'like', "%{$search}%")
                        // Los OR van agrupados: sueltos se mezclarían con la
                        // correlación de la subconsulta y traerían todo.
                        ->orWhereHas('user', function ($u) use ($search) {
                            $u->where(function ($inner) use ($search) {
                                foreach (['name', 'email', 'identification', 'phone'] as $field) {
                                    $inner->orWhere($field, 'like', "%{$search}%");
                                }
                            });
                        });
                });
            })
            // Desde la ficha de un cliente se llega con su id, que no depende
            // de cómo esté escrito su nombre.
            ->when($request->query('customer'), fn ($query, $id) => $query->where('user_id', $id));

        $packages = $scoped()
            ->with(self::CUSTOMER_RELATIONS)
            // Lo anulado vive aparte, como una papelera: no aparece mezclado
            // con lo que el almacén tiene que mover, porque ya no se mueve.
            ->when(
                $request->query('status') === 'anulados',
                fn ($query) => $query->whereNotNull('voided_at'),
                fn ($query) => $query->whereNull('voided_at'),
            )
            // "activos" es todo lo que sigue en movimiento: lo que el almacén
            // mira la mayor parte del tiempo.
            ->when($request->query('status') === 'activos',
                fn ($query) => $query->whereIn('status', PackageTracker::openStatuses()))
            ->when(
                in_array($request->query('status'), PackageTracker::statuses(), true),
                fn ($query) => $query->where('status', $request->query('status')),
            )
            // La cola del almacén: llegaron a Miami y falta pesarlas. No es
            // un estado del recorrido, así que va por su propio filtro.
            ->when($request->query('status') === 'sin_procesar',
                fn ($query) => $query->unprocessed())
            ->latest()
            ->paginate((int) $request->query('per_page', 20));

        return response()->json([
            'data' => collect($packages->items())->map($this->present(...)),
            'meta' => [
                'current_page' => $packages->currentPage(),
                'last_page' => $packages->lastPage(),
                'total' => $packages->total(),
                // Para que la papelera muestre cuántos hay sin tener que
                // entrar a verla.
                'voided_total' => $scoped()->whereNotNull('voided_at')->count(),
                // Cuántas cajas esperan que alguien las pese, para el chip
                // de la pantalla y el aviso del menú.
                'unprocessed_total' => $scoped()->whereNull('voided_at')->unprocessed()->count(),
            ],
        ]);
    }

    /**
     * Registra un paquete recibido en Miami.
     *
     * El casillero es el mismo para toda la operación, así que no sirve para
     * saber de quién es la caja: el cliente se elige por id desde el buscador
     * de la app.
     */
    public function store(Request $request, PackageTracker $tracker): JsonResponse
    {
        $data = $request->validate([
            'customer_id' => ['required', 'integer'],
            'tracking_number' => ['required', 'string', 'max:60'],
            // El número del proveedor, si ya se conoce al recibir el paquete.
            'request_number' => ['nullable', 'string', 'max:60'],
            'weight_lb' => ['required', 'numeric', 'min:0.01', 'max:500'],
            // Envío consolidado: se cobra el peso tal cual, sin el mínimo.
            'exact_weight' => ['nullable', 'boolean'],
            'courier' => ['nullable', 'string', 'max:60'],
            'store' => ['nullable', 'string', 'max:60'],
            'description' => ['nullable', 'string', 'max:500'],
            'photos' => ['nullable', 'array', 'max:8'],
            'photos.*' => [File::types(['png', 'jpg', 'jpeg', 'webp'])->max(8192)],
            // Tarifa especial: se le cobra la libra más barata que de lista.
            'price_per_pound' => ['nullable', 'numeric', 'min:0.01'],
            // Lo que el envío costó de verdad. Si todavía no se sabe, queda
            // pendiente: inventarlo daría una ganancia que no es.
            'cost' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            // El colón se mueve todos los días, así que el cambio se digita
            // con el paquete y queda pegado a él.
            'exchange_rate' => ['nullable', 'numeric', 'min:1', 'max:5000'],
            // Una caja que se registra tarde puede ir ya en camino o incluso
            // en bodega. Entregar no entra: eso exige firma y va aparte.
            'status' => ['nullable', Rule::in(PackageTracker::manualStatuses())],
        ], [
            'photos.*.mimes' => 'Las fotos deben ser PNG, JPG o WEBP.',
            'photos.*.max' => 'Cada foto puede pesar hasta 8 MB.',
            'photos.max' => 'Hasta 8 fotos por paquete.',
            // Escritos a mano, como el resto: sin ellos sale el texto que
            // traiga el framework, y si las traducciones no resuelven en el
            // servidor el cliente termina leyendo "validation.min.numeric".
            'price_per_pound.numeric' => 'La tarifa tiene que ser un número.',
            'price_per_pound.min' => 'La tarifa no puede ser cero.',
            'cost.numeric' => 'El costo tiene que ser un número.',
            'cost.min' => 'El costo no puede ser negativo.',
            'cost.max' => 'Ese costo es demasiado alto; revisalo.',
            'exchange_rate.numeric' => 'El tipo de cambio tiene que ser un número.',
            'exchange_rate.min' => 'El tipo de cambio son colones por dólar, así que no puede ser menor que 1.',
            'exchange_rate.max' => 'Ese tipo de cambio es demasiado alto; revisalo.',
            'status.in' => 'Para entregar el paquete hay que registrar la firma de quien lo recibe.',
        ]);

        $customer = User::customers()->find($data['customer_id']);

        if (! $customer) {
            throw ValidationException::withMessages([
                'customer_id' => 'No encontramos ese cliente.',
            ]);
        }

        $tracking = strtoupper(trim($data['tracking_number']));

        // Un paquete que ya llegó a Miami pero que nadie pesó no es un
        // duplicado: es justamente el que se viene a completar. Registrarlo
        // otra vez crearía dos cajas donde hay una sola.
        $pending = Package::where('user_id', $customer->id)
            ->where('tracking_number', $tracking)
            ->unprocessed()
            ->first();

        if (! $pending && Package::where('user_id', $customer->id)->where('tracking_number', $tracking)->exists()) {
            throw ValidationException::withMessages([
                'tracking_number' => 'Ese paquete ya está registrado para este cliente.',
            ]);
        }

        $weight = round((float) $data['weight_lb'], 2);
        $exact = filter_var($data['exact_weight'] ?? false, FILTER_VALIDATE_BOOL);

        $listRate = (float) config('tikabox.price_per_pound');
        $pricePerPound = $this->rateFor($request, $data, $listRate);

        // Se cobra un mínimo aunque pese menos, salvo que se pida lo exacto.
        $billable = $exact
            ? $weight
            : max($weight, (float) config('tikabox.minimum_weight_lb'));

        $total = round($billable * $pricePerPound, 2);
        $cost = isset($data['cost']) ? round((float) $data['cost'], 2) : null;
        // Con tarifa especial se guarda lo que habría costado de lista, que es
        // lo que convierte esto en un descuento visible para el cliente.
        $list = $pricePerPound < $listRate ? round($billable * $listRate, 2) : null;

        $package = DB::transaction(function () use ($customer, $data, $tracking, $weight, $exact, $pricePerPound, $total, $cost, $list, $request, $pending) {
            // Si el cliente lo había prealertado, se enlaza y se marca recibida.
            $prealert = Prealert::where('user_id', $customer->id)
                ->where('tracking_number', $tracking)
                ->first();

            $prealert?->update(['status' => 'recibido']);

            // La ventana de la consolidación arranca con el primer paquete que
            // llega, no cuando el cliente la creó: si se contara desde antes,
            // el plazo correría mientras todavía no había nada que esperar.
            $prealert?->consolidation?->activateOnFirstArrival();

            $attributes = [
                'user_id' => $customer->id,
                'registered_by' => $request->user()->id,
                'prealert_id' => $prealert?->id ?? $pending?->prealert_id,
                'tracking_number' => $tracking,
                'request_number' => trim((string) ($data['request_number'] ?? '')) ?: null,
                'courier' => $data['courier'] ?? null,
                'store' => $data['store'] ?? null,
                'description' => $data['description'] ?? null,
                'weight_lb' => $weight,
                'exact_weight' => $exact,
                'price_per_pound' => $pricePerPound,
                'total' => $total,
                // Lo que nos cuesta y el cambio del día quedan pegados al
                // paquete: así la ganancia de un mes cerrado no se mueve
                // después.
                'cost' => $cost,
                'exchange_rate' => round(
                    (float) ($data['exchange_rate'] ?? config('tikabox.exchange_rate')),
                    2,
                ),
                'original_total' => $list,
                'price_adjusted_by' => $list ? $request->user()->id : null,
                'price_adjusted_at' => $list ? now() : null,
                // Lo normal es que la caja se registre al llegar, pero una
                // que se anota tarde puede ir ya en camino.
                'status' => $data['status'] ?? 'recibido',
                // Queda pesado y cobrado: desde acá sí es una venta.
                'processed_at' => now(),
            ];

            if ($pending) {
                // La fecha de llegada se respeta: la puso el almacén de
                // Miami y es anterior a que alguien abriera la caja.
                $pending->update($attributes);

                return $pending;
            }

            return Package::create([...$attributes, 'received_at' => now()]);
        });

        foreach ($request->file('photos') ?? [] as $photo) {
            PackagePhoto::create([
                'package_id' => $package->id,
                'path' => $photo->store("packages/{$customer->id}", 'local'),
            ]);
        }

        $fresh = $package->fresh()->load(self::CUSTOMER_RELATIONS);

        // Si la caja ya estaba anotada como llegada, el cliente ya recibió
        // ese aviso y el estado no cambió: mandarlo otra vez sería el mismo
        // correo dos veces por el mismo paso.
        if (! $pending) {
            $tracker->record($fresh, $request->user());
        }

        return response()->json([
            'data' => $this->present($fresh),
        ], 201);
    }

    public function updateStatus(Request $request, Package $package, PackageTracker $tracker): JsonResponse
    {
        $data = $request->validate([
            // 'entregado' no entra acá: la entrega se firma, ver deliver().
            'status' => ['required', Rule::in(PackageTracker::manualStatuses())],
            'note' => ['nullable', 'string', 'max:200'],
        ], [
            'status.in' => 'Para entregar el paquete hay que registrar la firma de quien lo recibe.',
        ]);

        // Sin cambio real no se avisa: nadie quiere el mismo correo dos veces.
        if ($package->status === $data['status']) {
            return response()->json(['data' => $this->present($package->load(self::CUSTOMER_RELATIONS))]);
        }

        $package->update(['status' => $data['status'], 'delivered_at' => null]);

        $fresh = $package->fresh()->load(self::CUSTOMER_RELATIONS);
        $tracker->record($fresh, $request->user(), $data['note'] ?? null);

        return response()->json(['data' => $this->present($fresh)]);
    }

    /**
     * Entrega el paquete con constancia: quién lo recibió y su firma.
     *
     * La firma llega como imagen desde el panel; se guarda en el disco
     * privado porque es un dato personal del cliente.
     */
    public function deliver(Request $request, Package $package, PackageTracker $tracker): JsonResponse
    {
        $data = $request->validate([
            'delivered_to_name' => ['required', 'string', 'max:120'],
            'delivered_to_identification' => ['nullable', 'string', 'max:30'],
            'signature' => ['required', File::types(['png', 'jpg', 'jpeg'])->max(2048)],
        ], [
            'delivered_to_name.required' => 'Escribí el nombre de quien recibe.',
            'signature.required' => 'Falta la firma de quien recibe.',
        ]);

        if ($package->status === 'entregado') {
            throw ValidationException::withMessages([
                'status' => 'Este paquete ya figura como entregado.',
            ]);
        }

        // Sin pesar, el monto es cero: entregarlo así es regalarlo y
        // después no hay cómo cobrarlo.
        if ($package->processed_at === null) {
            throw ValidationException::withMessages([
                'status' => 'Este paquete todavía no se ha pesado. Registralo antes de entregarlo.',
            ]);
        }

        $package->update([
            'status' => 'entregado',
            'delivered_at' => now(),
            'delivered_to_name' => $data['delivered_to_name'],
            'delivered_to_identification' => $data['delivered_to_identification'] ?? null,
            'signature_path' => $request->file('signature')->store(
                "signatures/{$package->user_id}",
                'local',
            ),
        ]);

        $fresh = $package->fresh()->load(self::CUSTOMER_RELATIONS);
        $tracker->record($fresh, $request->user(), 'Recibido por '.$data['delivered_to_name']);

        return response()->json(['data' => $this->present($fresh)]);
    }

    /**
     * Entrega varios paquetes de una sola vez.
     *
     * En el mostrador la gente retira todo junto, firma una vez y paga una
     * vez. Entregarlos de a uno obligaba a repetir la firma y a cobrar por
     * separado algo que se cobró junto.
     *
     * Todos tienen que ser del mismo cliente: una firma vale por lo que esa
     * persona recibió, no por los paquetes de otro que iban en la misma
     * tanda.
     */
    public function deliverBatch(Request $request, PackageTracker $tracker): JsonResponse
    {
        $data = $request->validate([
            'package_ids' => ['required', 'array', 'min:1', 'max:50'],
            'package_ids.*' => ['integer'],
            'delivered_to_name' => ['required', 'string', 'max:120'],
            'delivered_to_identification' => ['nullable', 'string', 'max:30'],
            'signature' => ['required', File::types(['png', 'jpg', 'jpeg'])->max(2048)],
            'collected_by' => ['required', 'string', 'max:80'],
            'payment_method' => ['required', 'string', Rule::in(CatalogOption::paymentMethods())],
            'payment_reference' => ['nullable', 'string', 'max:60'],
        ], [
            'package_ids.required' => 'Elegí al menos un paquete.',
            'delivered_to_name.required' => 'Escribí el nombre de quien recibe.',
            'signature.required' => 'Falta la firma de quien recibe.',
            'collected_by.required' => 'Indicá quién cobró.',
            'payment_method.required' => 'Indicá cómo se pagó.',
            'payment_method.in' => 'Esa forma de pago ya no está disponible.',
        ]);

        $packages = Package::whereIn('id', array_unique($data['package_ids']))->get();

        if ($packages->count() !== count(array_unique($data['package_ids']))) {
            throw ValidationException::withMessages([
                'package_ids' => 'Alguno de esos paquetes ya no existe.',
            ]);
        }

        if ($packages->contains(fn (Package $one) => $one->processed_at === null)) {
            throw ValidationException::withMessages([
                'package_ids' => 'Alguno todavía no se ha pesado. Registralo antes de entregarlo.',
            ]);
        }

        if ($packages->pluck('user_id')->unique()->count() > 1) {
            throw ValidationException::withMessages([
                'package_ids' => 'Los paquetes son de clientes distintos. Entregá los de cada uno por separado.',
            ]);
        }

        $entregado = $packages->firstWhere('status', 'entregado');

        if ($entregado) {
            throw ValidationException::withMessages([
                'package_ids' => "El paquete {$entregado->tracking_number} ya figura como entregado.",
            ]);
        }

        $anulado = $packages->first(fn (Package $package) => $package->voided_at !== null);

        if ($anulado) {
            throw ValidationException::withMessages([
                'package_ids' => "El paquete {$anulado->tracking_number} está anulado y no se entrega.",
            ]);
        }

        // Una sola firma para todos: es la que esa persona dio al retirar.
        $signature = $request->file('signature')->store(
            "signatures/{$packages->first()->user_id}",
            'local',
        );

        DB::transaction(function () use ($packages, $data, $signature) {
            foreach ($packages as $package) {
                $package->update([
                    'status' => 'entregado',
                    'delivered_at' => now(),
                    'delivered_to_name' => $data['delivered_to_name'],
                    'delivered_to_identification' => $data['delivered_to_identification'] ?? null,
                    'signature_path' => $signature,
                    'collected_by' => trim($data['collected_by']),
                    'payment_method' => $data['payment_method'],
                    'payment_reference' => $data['payment_reference'] ?? null,
                ]);
            }
        });

        foreach ($packages as $package) {
            $tracker->record(
                $package->fresh(),
                $request->user(),
                'Recibido por '.$data['delivered_to_name'],
            );
        }

        $fresh = Package::whereIn('id', $packages->pluck('id'))
            ->with(self::CUSTOMER_RELATIONS)
            ->get();

        return response()->json([
            'data' => $fresh->map($this->present(...)),
            'meta' => ['collected' => round((float) $fresh->sum('total'), 2)],
        ]);
    }

    /**
     * Precio especial para un cliente.
     *
     * El cobro por tarifa queda guardado aparte para saber cuánto se rebajó, y
     * el ajuste anota quién lo hizo: es plata de la empresa.
     */
    /**
     * Lo que se le cobra la libra a este paquete.
     *
     * Se le puede hacer precio cobrándosela más barata que la de lista; más
     * cara no, porque eso sería un recargo y no es lo que esta pantalla hace.
     *
     * Cambiar lo que se cobra es cosa de administración, igual que el precio
     * especial que se hace después de registrar: si cualquiera del almacén
     * pudiera rebajar la tarifa, ese control no existiría.
     *
     * @param  array<string, mixed>  $data
     */
    /** Las libras que se cobran: el mínimo aplica salvo envío consolidado. */
    private function billableWeight(Package $package): float
    {
        $weight = (float) $package->weight_lb;

        return $package->exact_weight
            ? $weight
            : max($weight, (float) config('tikabox.minimum_weight_lb'));
    }

    private function rateFor(Request $request, array $data, float $listRate): float
    {
        $rate = $data['price_per_pound'] ?? null;

        if ($rate === null) {
            return $listRate;
        }

        abort_unless($request->user()->isAdmin(), 403, 'Solo administración hace precio.');

        $rate = round((float) $rate, 2);

        if ($rate > $listRate) {
            throw ValidationException::withMessages([
                'price_per_pound' => "La tarifa es de \${$listRate} la libra: no se puede cobrar más.",
            ]);
        }

        return $rate;
    }

    /**
     * Anota o corrige el número de solicitud.
     *
     * Muchas veces la caja llega antes que el número del proveedor, así
     * que se registra sin él y aparece después. Y cuando aparece, suele
     * venir mal copiado: es el dato con el que la gente pregunta por su
     * paquete, así que tiene que poder arreglarse sin volver a registrar
     * nada.
     *
     * Se deja incluso en un paquete entregado: el número no cambia nada
     * de la plata ni del recorrido, y a veces es justo después de entregar
     * cuando hay que buscar la caja por él.
     */
    public function updateRequestNumber(Request $request, Package $package): JsonResponse
    {
        $data = $request->validate([
            'request_number' => ['nullable', 'string', 'max:60'],
        ], [
            'request_number.max' => 'El número de solicitud es muy largo.',
        ]);

        $numero = trim((string) ($data['request_number'] ?? '')) ?: null;

        $package->update(['request_number' => $numero]);

        return response()->json([
            'data' => $this->present($package->fresh(self::CUSTOMER_RELATIONS)),
        ]);
    }

    public function adjustPrice(Request $request, Package $package): JsonResponse
    {
        abort_unless($request->user()->isAdmin(), 403, 'Solo administración cambia el precio.');

        $data = $request->validate([
            'price_per_pound' => ['required', 'numeric', 'min:0.01'],
        ]);

        if ($package->status === 'entregado') {
            throw ValidationException::withMessages([
                'price_per_pound' => 'Este paquete ya se entregó y se cobró.',
            ]);
        }

        // El mismo camino que al registrar: se hace precio bajando la tarifa
        // por libra, no fijando un total a mano. Dos formas de hacer lo mismo
        // dan dos resultados distintos en cuanto alguien se equivoca.
        $listRate = (float) config('tikabox.price_per_pound');
        $rate = $this->rateFor($request, $data, $listRate);
        $billable = $this->billableWeight($package);

        $package->update([
            'price_per_pound' => $rate,
            'total' => round($billable * $rate, 2),
            // Lo que habría costado de lista es lo que el cliente ve tachado.
            'original_total' => $rate < $listRate ? round($billable * $listRate, 2) : null,
            'price_adjusted_by' => $request->user()->id,
            'price_adjusted_at' => now(),
        ]);

        return response()->json([
            'data' => $this->present($package->fresh()->load(self::CUSTOMER_RELATIONS)),
        ]);
    }

    /** Una de las fotos de la caja al llegar al almacén. */
    public function photo(Request $request, Package $package, PackagePhoto $photo): StreamedResponse
    {
        abort_unless(
            $package->user_id === $request->user()->id || $request->user()->isStaff(),
            404,
        );

        abort_unless($photo->package_id === $package->id, 404);

        $disk = Storage::disk('local');
        abort_unless($disk->exists($photo->path), 404);

        return $disk->response(
            $photo->path,
            'paquete-'.$package->tracking_number.'.'.pathinfo($photo->path, PATHINFO_EXTENSION),
            ['Content-Disposition' => 'inline'],
        );
    }

    /** La firma guardada, para el comprobante. */
    public function signature(Request $request, Package $package): StreamedResponse
    {
        // El dueño del paquete y el personal pueden verla; nadie más.
        abort_unless(
            $package->user_id === $request->user()->id || $request->user()->isStaff(),
            404,
        );

        abort_unless($package->signature_path, 404);

        $disk = Storage::disk('local');
        abort_unless($disk->exists($package->signature_path), 404);

        return $disk->response(
            $package->signature_path,
            'firma-'.$package->tracking_number.'.png',
            ['Content-Disposition' => 'inline'],
        );
    }

    /**
     * Manda un paquete al basurero.
     *
     * Solo las cajas que nadie pesó: en cuanto hay peso hay monto, y un
     * monto es una venta. Esas se anulan desde Finanzas, que deja escrito
     * el motivo y las saca de los totales sin desaparecerlas del historial
     * del cliente. Borrarlas sería tapar plata en vez de explicarla.
     *
     * No se borra de la base: la fila queda marcada con quién la borró y
     * se puede devolver entera desde el basurero.
     */
    public function destroy(Request $request, Package $package): JsonResponse
    {
        if ($package->status === 'entregado') {
            throw ValidationException::withMessages([
                'status' => 'Un paquete entregado no se puede eliminar.',
            ]);
        }

        if ($package->processed_at !== null) {
            throw ValidationException::withMessages([
                'status' => 'Este paquete ya está pesado y cobrado. Para que deje de contar, anulalo desde Finanzas.',
            ]);
        }

        $package->forceFill(['deleted_by' => $request->user()->id])->save();
        $package->delete();

        return response()->json(['message' => 'Paquete eliminado.']);
    }

    /** Resumen para la pantalla de inicio de la app. */
    public function summary(): JsonResponse
    {
        return response()->json([
            'data' => [
                'recibidos_hoy' => Package::whereDate('received_at', today())->count(),
                'en_transito' => Package::where('status', 'en_transito')->count(),
                'listos' => Package::whereIn('status', ['bodega', 'en_ruta'])->count(),
                'entregados_mes' => Package::where('status', 'entregado')
                    ->whereMonth('delivered_at', now()->month)
                    ->whereYear('delivered_at', now()->year)
                    ->count(),
                'clientes' => User::customers()->count(),
            ],
        ]);
    }

    /**
     * A dónde hay que llevarle el paquete.
     *
     * @return array<string, mixed>|null
     */
    private function address(User $customer): ?array
    {
        $address = $customer->defaultShippingAddress;

        if (! $address) {
            return null;
        }

        return [
            'province' => $address->province?->name,
            'canton' => $address->canton?->name,
            'district' => $address->district?->name,
            'exact_address' => $address->exact_address,
            'latitude' => $address->latitude,
            'longitude' => $address->longitude,
        ];
    }

    /** @return array<string, mixed> */
    private function present(Package $package): array
    {
        return [
            'id' => $package->id,
            'tracking_number' => $package->tracking_number,
            'request_number' => $package->request_number,
            'voided' => $package->voided_at !== null,
            'void_reason' => $package->void_reason,
            'courier' => $package->courier,
            'store' => $package->store,
            'description' => $package->description,
            'weight_lb' => $package->weight_lb,
            'exact_weight' => $package->exact_weight,
            'price_per_pound' => $package->price_per_pound,
            'total' => $package->total,
            'original_total' => $package->original_total,
            'price_note' => $package->price_note,
            'price_adjusted_by' => $package->priceAdjustedBy?->fullName(),
            'status' => $package->status,
            // Llegó a Miami pero nadie lo ha pesado: no tiene peso ni monto
            // de verdad, y las pantallas tienen que decirlo en vez de
            // mostrar un cero que parece gratis.
            'processed' => $package->processed_at !== null,
            'received_at' => $package->received_at?->toDateTimeString(),
            'delivered_at' => $package->delivered_at?->toDateTimeString(),
            'delivered_to_name' => $package->delivered_to_name,
            'delivered_to_identification' => $package->delivered_to_identification,
            'collected_by' => $package->collected_by,
            'payment_method' => $package->payment_method,
            'payment_reference' => $package->payment_reference,
            'has_signature' => (bool) $package->signature_path,
            'photos' => $package->photos->map(fn (PackagePhoto $photo) => ['id' => $photo->id]),
            // Cada paso, con quién lo hizo: es el historial del paquete.
            'events' => $package->events->map(fn ($event) => [
                'id' => $event->id,
                'status' => $event->status,
                'note' => $event->note,
                'at' => $event->created_at->toDateTimeString(),
                'by' => $event->createdBy?->fullName(),
            ]),
            'payment' => ($report = $package->paymentReports->first())
                ? PaymentReportController::present($report)
                : null,
            'customer' => [
                'id' => $package->user->id,
                'locker_code' => $package->user->locker_code,
                'full_name' => $package->user->fullName(),
                'phone' => $package->user->phone,
                'address' => $this->address($package->user),
            ],
        ];
    }
}
