<?php

namespace App\Http\Controllers\Api\Staff;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\Impersonation;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Entrar a ver el panel como lo ve un cliente.
 *
 * Sirve para atender a alguien que no encuentra algo en su pantalla: se
 * mira lo mismo que mira él, en vez de pedirle capturas. Es también la
 * facultad más delicada del sistema, así que está cercada por todos lados:
 *
 *  - solo un administrador la abre (rol + habilidad del token, en la ruta);
 *  - solo contra una cuenta de cliente, nunca contra otro del personal;
 *  - el token prestado dura media hora y solo sirve para leer;
 *  - queda escrito en la bitácora quién entró, a qué cuenta y desde dónde.
 */
class ImpersonationController extends Controller
{
    /** Cuánto dura la sesión prestada antes de caducar sola. */
    private const MINUTOS = 30;

    public function store(Request $request, User $customer): JsonResponse
    {
        $admin = $request->user();

        // Entre personal, no. Si esto se permitiera, un administrador podría
        // saltar a la cuenta de otro y, desde ahí, a cualquier parte: la
        // sesión prestada dejaría de ser una ventana para ser una escalera.
        abort_if($customer->role !== 'cliente', 403,
            'Solo se puede ver la cuenta de un cliente.');

        abort_if($customer->is($admin), 403,
            'Esa ya es tu cuenta.');

        $visita = Impersonation::create([
            'admin_id' => $admin->id,
            'user_id' => $customer->id,
            'ip' => $request->ip(),
            'user_agent' => substr((string) $request->userAgent(), 0, 512),
        ]);

        // El nombre del token deja el rastro también del lado de Sanctum,
        // para poder cortar una sesión prestada desde la base si hiciera
        // falta, sin tener que adivinar cuál es.
        $token = $customer->createToken(
            "impersonation:{$admin->id}:{$visita->id}",
            ['impersonated'],
            now()->addMinutes(self::MINUTOS),
        );

        Log::warning('Un administrador entró a ver la cuenta de un cliente.', [
            'admin_id' => $admin->id,
            'admin_email' => $admin->email,
            'user_id' => $customer->id,
            'locker_code' => $customer->locker_code,
            'ip' => $request->ip(),
        ]);

        return response()->json([
            'token' => $token->plainTextToken,
            'expires_at' => $token->accessToken->expires_at,
            'user' => new UserResource($customer->load([
                'authorizedPersons',
                'defaultShippingAddress.province',
                'defaultShippingAddress.canton',
                'defaultShippingAddress.district',
            ])),
        ]);
    }

    /**
     * Devolver la cuenta.
     *
     * Se llama con el token prestado y lo borra. No devuelve un token de
     * administrador: si lo hiciera, el token prestado valdría tanto como el
     * del administrador y toda la cerca de arriba no serviría de nada. El
     * panel vuelve con el token propio, que nunca se tocó.
     */
    public function destroy(Request $request): JsonResponse
    {
        $user = $request->user();

        abort_unless($user->isImpersonated(), 403,
            'Esta sesión no es prestada.');

        $token = $user->currentAccessToken();

        // El nombre trae el id de la visita: así se cierra la de verdad y no
        // la última que haya abierto ese administrador.
        if (preg_match('/^impersonation:\d+:(\d+)$/', (string) $token->name, $m)) {
            Impersonation::whereKey((int) $m[1])->whereNull('ended_at')
                ->update(['ended_at' => now()]);
        }

        $token->delete();

        return response()->json(['message' => 'Volviste a tu cuenta.']);
    }
}
