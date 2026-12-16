<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Services\MiamiWarehouse;
use App\Services\WarehouseUnavailable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * La consulta de la portada: "¿mi paquete ya llegó a Miami?".
 *
 * Contesta sin sesión, así que cualquiera puede probar números ajenos. Por
 * eso devuelve lo mínimo —si llegó y cuándo— y nunca de quién es, qué trae
 * ni cuánto cuesta: con el número de rastreo de un tercero no se saca nada
 * que no estuviera ya en el correo de la tienda.
 *
 * No se mira nuestra base, sino el almacén de Miami. Un paquete que todavía
 * no está prealertado igual se puede consultar, que es justo el caso de
 * quien aún no tiene cuenta y viene a probar el servicio.
 */
class TrackController extends Controller
{
    public function show(Request $request, MiamiWarehouse $warehouse): JsonResponse
    {
        $data = $request->validate([
            'tracking_number' => ['required', 'string', 'min:4', 'max:60'],
        ], [
            'tracking_number.required' => 'Escribí el número de rastreo.',
            'tracking_number.min' => 'Ese número de rastreo es muy corto.',
        ]);

        if (! Setting::enabled('logistics_sync_enabled')) {
            return response()->json([
                'available' => false,
                'message' => 'La consulta en línea está fuera de servicio por el momento. '.
                    'Escribinos por WhatsApp y lo revisamos.',
            ], 503);
        }

        $tracking = strtoupper(trim($data['tracking_number']));

        try {
            // La variante que revienta: decirle "no ha llegado" cuando en
            // realidad el almacén está caído sería mentirle.
            $arrivedAt = $warehouse->arrivedAtOrFail($tracking);
        } catch (WarehouseUnavailable) {

            return response()->json([
                'available' => false,
                'message' => 'No pudimos consultar el almacén en este momento. '.
                    'Probá de nuevo en unos minutos.',
            ], 503);
        }

        return response()->json([
            'available' => true,
            'tracking_number' => $tracking,
            'arrived' => $arrivedAt !== null,
            'arrived_at' => $arrivedAt?->toIso8601String(),
        ]);
    }
}
