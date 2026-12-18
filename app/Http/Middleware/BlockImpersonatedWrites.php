<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Mientras un administrador mira con los ojos de un cliente, la sesión es
 * de solo lectura.
 *
 * Va en el grupo entero de la API y no ruta por ruta a propósito: una lista
 * de rutas prohibidas se desactualiza el día que alguien agrega la primera
 * y no se acuerda de venir acá. Acá la regla es al revés —todo lo que
 * escribe está cerrado— y la excepción hay que pedirla a mano.
 *
 * Así nadie puede, desde esa sesión prestada, pedir un paquete, cambiar la
 * dirección de entrega, escribir a soporte en nombre del cliente ni tocarle
 * la contraseña. Mirar es mirar.
 */
class BlockImpersonatedWrites
{
    /** Lo único que una sesión prestada puede hacer además de leer. */
    private const PERMITIDO = [
        'impersonation.stop',
        'logout',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $seguro = in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true);

        if ($seguro || in_array($request->route()?->getName(), self::PERMITIDO, true)) {
            return $next($request);
        }

        // El token se busca a mano en vez de preguntarle al guard.
        //
        // Son dos razones y las dos muerden. Este middleware corre antes
        // que `auth:sanctum`, y el guard por defecto es `web`, que con un
        // Bearer devuelve null: la protección quedaría apagada sin que
        // nadie lo notara. Y pedirle el usuario al guard acá lo deja
        // resuelto y guardado para el resto del proceso, así que bajo
        // Octane —donde el proceso atiende una petición tras otra— la
        // siguiente entraría autenticada como quien pasó antes.
        $bearer = $request->bearerToken();

        if ($bearer === null) {
            return $next($request);
        }

        $token = PersonalAccessToken::findToken($bearer);

        if ($token && in_array('impersonated', (array) $token->abilities, true)) {
            return response()->json([
                'message' => 'Estás viendo la cuenta como el cliente. Para hacer cambios, volvé a tu cuenta.',
            ], 403);
        }

        return $next($request);
    }
}
