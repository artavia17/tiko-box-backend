<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Ajustes editables desde administración. */
class SettingTest extends TestCase
{
    use RefreshDatabase;

    private function signIn(string $role): User
    {
        $user = User::factory()->create(['role' => $role]);

        $this->actingAs($user);
        $user->withAccessToken($user->createToken('test', ['staff'])->accessToken);

        return $user;
    }

    /** Sin nada guardado, lo que contesta es el valor del código. */
    public function test_sin_guardar_nada_devuelve_los_valores_por_defecto(): void
    {
        $this->signIn('empleado');

        $this->getJson('/api/staff/settings')
            ->assertOk()
            ->assertJsonPath(
                'data.whatsapp_location_message',
                Setting::DEFAULTS['whatsapp_location_message'],
            );
    }

    public function test_el_administrador_cambia_el_mensaje(): void
    {
        $this->signIn('admin');

        $this->putJson('/api/staff/settings', [
            'whatsapp_location_message' => 'Hola [nombre], mandanos tu ubicación.',
        ])
            ->assertOk()
            ->assertJsonPath('data.whatsapp_location_message', 'Hola [nombre], mandanos tu ubicación.');

        $this->signIn('empleado');

        $this->getJson('/api/staff/settings')
            ->assertJsonPath('data.whatsapp_location_message', 'Hola [nombre], mandanos tu ubicación.');
    }

    public function test_un_empleado_no_cambia_los_ajustes(): void
    {
        $this->signIn('empleado');

        $this->putJson('/api/staff/settings', [
            'whatsapp_location_message' => 'Lo que sea',
        ])->assertForbidden();
    }

    public function test_el_mensaje_no_puede_quedar_vacio(): void
    {
        $this->signIn('admin');

        $this->putJson('/api/staff/settings', ['whatsapp_location_message' => ''])
            ->assertJsonValidationErrors('whatsapp_location_message');
    }

    /**
     * Un sí o no viaja como booleano, no como texto.
     *
     * La tabla guarda "0", y ese "0" en JavaScript es verdadero: la
     * pantalla pintaba "Activa" lo que estaba apagado, y al refrescar
     * parecía que el cambio no se había guardado.
     */
    public function test_un_ajuste_apagado_viaja_apagado(): void
    {
        $this->signIn('admin');

        $this->putJson('/api/staff/settings', ['logistics_sync_enabled' => false])
            ->assertOk()
            ->assertJsonPath('data.logistics_sync_enabled', false);

        // Y sigue apagado al volver a pedirlo, que es lo que hace la
        // pantalla al refrescar.
        $this->getJson('/api/staff/settings')
            ->assertJsonPath('data.logistics_sync_enabled', false);

        $this->assertFalse(Setting::enabled('logistics_sync_enabled'));

        $this->putJson('/api/staff/settings', ['logistics_sync_enabled' => true])
            ->assertJsonPath('data.logistics_sync_enabled', true);

        $this->getJson('/api/staff/settings')
            ->assertJsonPath('data.logistics_sync_enabled', true);
    }

    public function test_por_defecto_la_sincronizacion_viene_encendida(): void
    {
        $this->signIn('admin');

        $this->getJson('/api/staff/settings')
            ->assertJsonPath('data.logistics_sync_enabled', true);
    }

    /** Cambiar un ajuste no debe borrar el otro. */
    public function test_se_manda_uno_solo_sin_pisar_el_resto(): void
    {
        $this->signIn('admin');

        $this->putJson('/api/staff/settings', [
            'whatsapp_location_message' => 'Hola [nombre].',
        ])->assertOk();

        $this->putJson('/api/staff/settings', ['logistics_sync_enabled' => false])
            ->assertOk()
            ->assertJsonPath('data.whatsapp_location_message', 'Hola [nombre].');
    }
}
