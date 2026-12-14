<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Services\ArrivalSync;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Lo que dispara el reloj de afuera.
 *
 * No hay sesión acá: quien llama es un cron, no una persona. A cambio, no
 * devuelve nada del negocio —solo si corrió— porque es la única ruta del
 * sistema que contesta sin saber quién pregunta, y lo que no manda no se
 * le puede sacar a nadie que adivine la URL.
 */
class JobController extends Controller
{
    public function syncArrivals(Request $request, ArrivalSync $sync): JsonResponse
    {
        $this->authorizeJob($request);

        // Apagado desde administración: se contesta que todo bien para que
        // el cron no se llene de errores rojos por algo que se apagó a
        // propósito. Quien lo apagó lo va a correr a mano.
        if (! Setting::enabled('logistics_sync_enabled')) {
            return response()->json(['ok' => true, 'skipped' => true]);
        }

        $result = $sync->run();

        // El detalle va al log del servidor, no a la respuesta: así queda
        // para quien administra y no para quien llame la URL.
        Log::info('Sincronización con el almacén de Miami.', $result);

        return response()->json(['ok' => true]);
    }

    /**
     * La clave del cron.
     *
     * Se responde 404 y no 401 a propósito: para quien no la tiene, la ruta
     * no existe. Y sin clave configurada el endpoint tampoco existe, para
     * que un despliegue a medio configurar no quede abierto.
     */
    private function authorizeJob(Request $request): void
    {
        $expected = (string) config('tikabox.logistics.job_token');

        abort_if($expected === '', 404);

        $given = (string) ($request->header('X-Job-Token') ?: $request->query('token', ''));

        // Comparación de tiempo constante: con == se puede adivinar la clave
        // carácter por carácter midiendo cuánto tarda en contestar.
        abort_unless(hash_equals($expected, $given), 404);
    }
}
