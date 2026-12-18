<?php

namespace App\Http\Controllers\Api\Staff;

use App\Http\Controllers\Controller;
use App\Models\Package;
use App\Models\Prealert;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * El basurero: todo lo que se sacó de circulación y no se perdió.
 *
 * Tres cosas distintas que comparten el mismo destino. Una prealerta
 * borrada y una llegada borrada son avisos que no debieron existir. Una
 * venta anulada sí existió: el paquete se movió de verdad, pero no se le
 * cobra a nadie. Van juntas porque quien viene acá viene con una sola
 * pregunta —"¿dónde quedó aquello?"— y no sabe de antemano en cuál de las
 * tres cayó.
 *
 * Nada de lo que se ve acá está borrado de la base. Todo se puede devolver.
 */
class TrashController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $search = trim((string) $request->query('search'));
        $tipo = (string) $request->query('type');

        $paquetes = $tipo === 'prealertas' ? collect() : $this->paquetes($search, $tipo);
        $prealertas = in_array($tipo, ['paquetes', 'anulados'], true)
            ? collect()
            : $this->prealertas($search);

        // Lo más reciente primero, sin importar de qué montón viene: quien
        // busca algo que acaba de borrar lo quiere arriba.
        $filas = $paquetes->concat($prealertas)
            ->sortByDesc('at')
            ->values();

        return response()->json([
            'data' => $filas,
            'meta' => [
                'total' => $filas->count(),
                'paquetes' => Package::onlyTrashed()->count(),
                'prealertas' => Prealert::onlyTrashed()->count(),
                'anulados' => Package::whereNotNull('voided_at')->count(),
            ],
        ]);
    }

    /** Devuelve algo del basurero a donde estaba. */
    public function restore(Request $request): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', 'in:paquete,prealerta,anulado'],
            'id' => ['required', 'integer'],
        ]);

        if ($data['type'] === 'prealerta') {
            $prealerta = Prealert::onlyTrashed()->findOrFail($data['id']);
            $prealerta->restore();
            $prealerta->forceFill(['deleted_by' => null])->save();

            return response()->json(['message' => 'Prealerta restaurada.']);
        }

        if ($data['type'] === 'paquete') {
            $paquete = Package::onlyTrashed()->findOrFail($data['id']);
            $paquete->restore();
            $paquete->forceFill(['deleted_by' => null])->save();

            return response()->json(['message' => 'Paquete restaurado.']);
        }

        // Desanular es devolverle la venta a finanzas, así que el motivo y
        // quién la anuló se van con ella: dejarlos sería decir que sigue
        // anulada.
        $paquete = Package::whereNotNull('voided_at')->findOrFail($data['id']);
        $paquete->forceFill([
            'voided_at' => null,
            'void_reason' => null,
            'voided_by' => null,
        ])->save();

        return response()->json(['message' => 'Venta restaurada.']);
    }

    /** @return Collection<int, array<string, mixed>> */
    private function paquetes(string $search, string $tipo)
    {
        $consulta = Package::withTrashed()
            ->with(['user:id,first_name,last_name,second_last_name,locker_code', 'deletedBy:id,name', 'voidedBy:id,name'])
            ->when($tipo === 'paquetes', fn ($q) => $q->onlyTrashed())
            ->when($tipo === 'anulados', fn ($q) => $q->withoutTrashed()->whereNotNull('voided_at'))
            ->when($tipo === '', fn ($q) => $q->where(
                fn ($inner) => $inner->whereNotNull('deleted_at')->orWhereNotNull('voided_at'),
            ))
            ->when($search !== '', fn ($q) => $q->where(
                fn ($inner) => $inner->where('tracking_number', 'like', "%{$search}%")
                    ->orWhere('request_number', 'like', "%{$search}%")
                    ->orWhereHas('user', fn ($u) => $u->where('name', 'like', "%{$search}%")),
            ))
            ->limit(200)
            ->get();

        return $consulta->map(function (Package $package) {
            $borrado = $package->deleted_at !== null;

            return [
                'key' => ($borrado ? 'paquete-' : 'anulado-').$package->id,
                'id' => $package->id,
                'type' => $borrado ? 'paquete' : 'anulado',
                'label' => $borrado ? 'Paquete eliminado' : 'Venta anulada',
                'tracking_number' => $package->tracking_number,
                'request_number' => $package->request_number,
                // Un paquete sin pesar no tiene monto: mostrar $0.00 haría
                // creer que la caja no valía nada.
                'total' => $package->processed_at ? (float) $package->total : null,
                'weight_lb' => $package->processed_at ? (float) $package->weight_lb : null,
                'status' => $package->status,
                'reason' => $package->void_reason,
                'at' => ($borrado ? $package->deleted_at : $package->voided_at)?->toIso8601String(),
                'by' => $borrado ? $package->deletedBy?->name : $package->voidedBy?->name,
                'customer' => [
                    'id' => $package->user?->id,
                    'full_name' => $package->user?->fullName(),
                    'locker_code' => $package->user?->locker_code,
                ],
            ];
        });
    }

    /** @return Collection<int, array<string, mixed>> */
    private function prealertas(string $search)
    {
        return Prealert::onlyTrashed()
            ->with(['user:id,first_name,last_name,second_last_name,locker_code', 'deletedBy:id,name', 'items'])
            ->when($search !== '', fn ($q) => $q->where(
                fn ($inner) => $inner->where('tracking_number', 'like', "%{$search}%")
                    ->orWhereHas('user', fn ($u) => $u->where('name', 'like', "%{$search}%")),
            ))
            ->limit(200)
            ->get()
            ->map(fn (Prealert $prealert) => [
                'key' => 'prealerta-'.$prealert->id,
                'id' => $prealert->id,
                'type' => 'prealerta',
                'label' => 'Prealerta eliminada',
                'tracking_number' => $prealert->tracking_number,
                'request_number' => null,
                'total' => null,
                'weight_lb' => null,
                'status' => $prealert->status,
                'reason' => null,
                'at' => $prealert->deleted_at?->toIso8601String(),
                'by' => $prealert->deletedBy?->name,
                'customer' => [
                    'id' => $prealert->user?->id,
                    'full_name' => $prealert->user?->fullName(),
                    'locker_code' => $prealert->user?->locker_code,
                ],
            ]);
    }
}
