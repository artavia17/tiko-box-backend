<?php

namespace Tests\Feature;

use App\Models\Package;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Que la puerta del almacén esté cerrada para un cliente.
 *
 * El barrido existe porque la seguridad de una ruta nueva depende de que
 * quien la escribió se acordara de meterla en el grupo correcto. Esto lo
 * comprueba por él, una por una, con el token que de verdad tiene un
 * cliente en el navegador.
 */
class StaffRoutesAreClosedTest extends TestCase
{
    use RefreshDatabase;

    public function test_ninguna_ruta_del_almacen_se_abre_con_un_token_de_cliente(): void
    {
        $victima = User::factory()->create(['role' => 'cliente', 'email_verified_at' => now()]);
        $atacante = User::factory()->create(['role' => 'cliente', 'email_verified_at' => now()]);

        // El comodín `*` es el que lleva el token de un cliente de verdad.
        $token = $atacante->createToken('tikabox', ['*'])->plainTextToken;

        $pasaron = [];
        $probadas = 0;

        foreach (Route::getRoutes() as $ruta) {
            if (! str_starts_with($ruta->uri(), 'api/staff')) {
                continue;
            }

            foreach ($ruta->methods() as $metodo) {
                // El login del personal es público: pide credenciales, y
                // eso ya lo cuidan sus propios tests.
                if (in_array($metodo, ['HEAD', 'OPTIONS'], true) || $ruta->uri() === 'api/staff/login') {
                    continue;
                }

                $url = preg_replace('/\{[^}]+\}/', (string) $victima->id, $ruta->uri());

                $this->app['auth']->forgetGuards();
                $respuesta = $this->withToken($token)->json($metodo, '/'.$url);
                $probadas++;

                // 403 y nada más. Cualquier otra cosa —un 404, un 422—
                // significa que la petición pasó la puerta y se murió más
                // adentro, que es justo lo que no puede pasar.
                if ($respuesta->status() !== 403) {
                    $pasaron[] = "{$metodo} /{$url} → {$respuesta->status()}";
                }
            }
        }

        $this->assertGreaterThan(30, $probadas, 'El barrido no encontró rutas: algo cambió en los nombres.');
        $this->assertSame([], $pasaron, 'Rutas del almacén que no contestaron 403 a un cliente.');
    }

    /**
     * Un id que existe y uno que no tienen que contestar igual.
     *
     * Si no, cualquiera puede ir probando números desde afuera y armar el
     * censo: cuántos paquetes hay, cuántos usuarios, cuáles existen. Eso
     * pasa cuando la ruta resuelve el {package} antes de mirar la sesión.
     */
    public function test_no_se_puede_adivinar_que_existe_probando_numeros(): void
    {
        $victima = User::factory()->create(['role' => 'cliente', 'email_verified_at' => now()]);

        $paquete = Package::create([
            'user_id' => $victima->id,
            'tracking_number' => 'SECRETO1',
            'request_number' => 'R1',
            'weight_lb' => 1,
            'price_per_pound' => 6.5,
            'total' => 6.5,
            'status' => 'recibido',
            'received_at' => now(),
            'processed_at' => now(),
        ]);

        foreach ([$paquete->id, 999999] as $id) {
            $this->app['auth']->forgetGuards();
            $this->withHeaders(['Authorization' => ''])
                ->patchJson("/api/staff/packages/{$id}/status", ['status' => 'bodega'])
                ->assertUnauthorized();
        }
    }
}
