<?php

namespace Tests\Feature;

use App\Models\Impersonation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Ver el panel como lo ve un cliente.
 *
 * Lo que se prueba acá no es que la función sirva, sino que no se pueda
 * abusar de ella: quién la abre, contra quién, qué permite hacer la sesión
 * prestada y qué queda escrito.
 */
class ImpersonationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Una petición con este token, como si llegara de cero.
     *
     * Entre dos peticiones de un mismo test el guard se queda con el
     * usuario que resolvió en la anterior, y entonces la segunda contesta
     * como el primero: sin esto los tests dirían que todo está bien.
     * En producción cada petición arranca con el contenedor limpio.
     */
    private function con(string $token): self
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($token);
    }

    /** El formulario de la cuenta va completo o el servidor lo rechaza por otra razón. */
    private function datosDeCuenta(User $user): array
    {
        return [
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'phone' => '8888-8888',
            'email' => $user->email,
        ];
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin', 'email_verified_at' => now()]);
    }

    private function cliente(): User
    {
        return User::factory()->create(['role' => 'cliente', 'email_verified_at' => now()]);
    }

    /** El token que usa de verdad el personal: habilidad `staff`, no comodín. */
    private function comoStaff(User $user): string
    {
        return $user->createToken('tikabox', ['staff'])->plainTextToken;
    }

    private function comoCliente(User $user): string
    {
        return $user->createToken('tikabox', ['*'])->plainTextToken;
    }

    private function prestada(User $admin, User $cliente): string
    {
        return $this->con($this->comoStaff($admin))
            ->postJson("/api/staff/customers/{$cliente->id}/impersonate")
            ->json('token');
    }

    public function test_un_administrador_entra_a_ver_la_cuenta_del_cliente(): void
    {
        $admin = $this->admin();
        $cliente = $this->cliente();

        $respuesta = $this->con($this->comoStaff($admin))
            ->postJson("/api/staff/customers/{$cliente->id}/impersonate");

        $respuesta->assertOk()
            ->assertJsonPath('user.id', $cliente->id)
            ->assertJsonStructure(['token', 'expires_at', 'user']);

        // Y con ese token el panel contesta como si fuera el cliente.
        $this->con($respuesta->json('token'))
            ->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('data.id', $cliente->id)
            ->assertJsonPath('impersonated', true);
    }

    public function test_la_sesion_prestada_caduca_sola(): void
    {
        $admin = $this->admin();
        $cliente = $this->cliente();

        $token = $this->prestada($admin, $cliente);

        $this->travel(31)->minutes();

        $this->con($token)->getJson('/api/me')->assertUnauthorized();
    }

    public function test_la_sesion_prestada_es_de_solo_lectura(): void
    {
        $admin = $this->admin();
        $cliente = $this->cliente();
        $token = $this->prestada($admin, $cliente);

        // Un cambio de datos, una prealerta y la contraseña: nada de eso.
        $this->con($token)->patchJson('/api/me', $this->datosDeCuenta($cliente))
            ->assertForbidden();

        $this->con($token)->postJson('/api/prealerts', [
            'tracking_number' => 'TBA999',
            'courier' => 'Amazon',
        ])->assertForbidden();

        $this->con($token)->putJson('/api/me/password', [
            'current_password' => 'password',
            'password' => 'otracosa123',
            'password_confirmation' => 'otracosa123',
        ])->assertForbidden();

        $cliente->refresh();
        $this->assertNotSame('8888-8888', $cliente->phone);
    }

    public function test_la_sesion_prestada_no_abre_el_almacen(): void
    {
        $admin = $this->admin();
        $cliente = $this->cliente();
        $token = $this->prestada($admin, $cliente);

        $this->con($token)->getJson('/api/staff/customers?search=x')->assertForbidden();
        $this->con($token)->getJson('/api/staff/stats')->assertForbidden();
    }

    /** La escalera: entrar a un cliente y desde ahí saltar a otra cuenta. */
    public function test_la_sesion_prestada_no_puede_prestarse_otra_vez(): void
    {
        $admin = $this->admin();
        $cliente = $this->cliente();
        $otro = $this->cliente();
        $token = $this->prestada($admin, $cliente);

        $this->con($token)
            ->postJson("/api/staff/customers/{$otro->id}/impersonate")
            ->assertForbidden();
    }

    public function test_un_empleado_no_puede_entrar_a_ninguna_cuenta(): void
    {
        $empleado = User::factory()->create(['role' => 'empleado', 'email_verified_at' => now()]);
        $cliente = $this->cliente();

        $this->con($this->comoStaff($empleado))
            ->postJson("/api/staff/customers/{$cliente->id}/impersonate")
            ->assertForbidden();

        $this->assertDatabaseCount('impersonations', 0);
    }

    public function test_un_cliente_no_puede_entrar_a_la_cuenta_de_otro(): void
    {
        $cliente = $this->cliente();
        $victima = $this->cliente();

        $this->con($this->comoCliente($cliente))
            ->postJson("/api/staff/customers/{$victima->id}/impersonate")
            ->assertForbidden();
    }

    public function test_sin_sesion_no_se_entra_a_ninguna_cuenta(): void
    {
        $cliente = $this->cliente();

        $this->postJson("/api/staff/customers/{$cliente->id}/impersonate")
            ->assertUnauthorized();
    }

    public function test_no_se_puede_entrar_a_la_cuenta_de_otro_administrador(): void
    {
        $admin = $this->admin();
        $otroAdmin = $this->admin();
        $empleado = User::factory()->create(['role' => 'empleado', 'email_verified_at' => now()]);

        foreach ([$otroAdmin, $empleado, $admin] as $objetivo) {
            $this->con($this->comoStaff($admin))
                ->postJson("/api/staff/customers/{$objetivo->id}/impersonate")
                ->assertForbidden();
        }

        $this->assertDatabaseCount('impersonations', 0);
    }

    public function test_queda_escrito_quien_entro_y_a_donde(): void
    {
        $admin = $this->admin();
        $cliente = $this->cliente();

        $this->prestada($admin, $cliente);

        $visita = Impersonation::sole();
        $this->assertSame($admin->id, $visita->admin_id);
        $this->assertSame($cliente->id, $visita->user_id);
        $this->assertNull($visita->ended_at);
    }

    public function test_devolver_la_cuenta_cierra_la_sesion_prestada(): void
    {
        $admin = $this->admin();
        $cliente = $this->cliente();
        $token = $this->prestada($admin, $cliente);

        $this->con($token)->postJson('/api/impersonation/stop')->assertOk();

        // El token prestado ya no sirve, y la visita queda cerrada.
        $this->con($token)->getJson('/api/me')->assertUnauthorized();
        $this->assertNotNull(Impersonation::sole()->ended_at);
    }

    /** El token propio del administrador nunca se tocó: sigue sirviendo. */
    public function test_el_token_del_administrador_sobrevive(): void
    {
        $admin = $this->admin();
        $cliente = $this->cliente();
        $suyo = $this->comoStaff($admin);

        $this->con($suyo)->postJson("/api/staff/customers/{$cliente->id}/impersonate")->assertOk();

        $this->con($suyo)->getJson('/api/staff/stats')->assertOk();
    }

    public function test_un_cliente_normal_no_cuenta_como_sesion_prestada(): void
    {
        $cliente = $this->cliente();

        // El token del cliente lleva el comodín `*`. Si la comprobación se
        // hiciera con `tokenCan`, el comodín diría que sí y el cliente
        // quedaría encerrado en una sesión de solo lectura en su propia
        // cuenta.
        $this->con($this->comoCliente($cliente))
            ->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('impersonated', false);

        $this->con($this->comoCliente($cliente))
            ->patchJson('/api/me', $this->datosDeCuenta($cliente))
            ->assertSuccessful();
    }

    public function test_no_se_puede_cerrar_una_sesion_que_no_es_prestada(): void
    {
        $cliente = $this->cliente();

        $this->con($this->comoCliente($cliente))
            ->postJson('/api/impersonation/stop')
            ->assertForbidden();
    }
}
