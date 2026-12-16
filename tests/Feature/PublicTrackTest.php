<?php

namespace Tests\Feature;

use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PublicTrackTest extends TestCase
{
    use RefreshDatabase;

    private const LLEGO = '<div class="alert alert-success33"><b>Paquete recibido en almacen:</b> TBA123 - '.
        '<strong>Fecha:</strong> 12/07/2026 10:59 AM</div>';

    private const NO_ESTA = '<div class="alert alert-danger">Paquete no disponible.</div>';

    protected function setUp(): void
    {
        parent::setUp();
        config(['tikabox.logistics.url' => 'https://ejemplo.test/listar']);
    }

    public function test_cualquiera_consulta_sin_cuenta(): void
    {
        Http::fake(['*' => Http::response(self::LLEGO)]);

        $this->postJson('/api/track', ['tracking_number' => 'tba123'])
            ->assertOk()
            ->assertJson(['available' => true, 'arrived' => true, 'tracking_number' => 'TBA123'])
            ->assertJsonPath('arrived_at', fn ($v) => str_starts_with($v, '2026-12-07'));
    }

    public function test_un_paquete_que_no_llego(): void
    {
        Http::fake(['*' => Http::response(self::NO_ESTA)]);

        $this->postJson('/api/track', ['tracking_number' => 'TBA999'])
            ->assertOk()
            ->assertJson(['available' => true, 'arrived' => false, 'arrived_at' => null]);
    }

    public function test_no_cuenta_de_quien_es_ni_cuanto_vale(): void
    {
        Http::fake(['*' => Http::response(self::LLEGO)]);

        $cuerpo = $this->postJson('/api/track', ['tracking_number' => 'TBA123'])->json();

        // La ruta no pide sesión: lo único que puede salir es si llegó.
        $this->assertSame(
            ['arrived', 'arrived_at', 'available', 'tracking_number'],
            collect(array_keys($cuerpo))->sort()->values()->all()
        );
    }

    public function test_apagada_no_sale_a_consultar(): void
    {
        Http::fake();
        Setting::updateOrCreate(['key' => 'logistics_sync_enabled'], ['value' => '0']);

        $this->postJson('/api/track', ['tracking_number' => 'TBA123'])->assertStatus(503);

        Http::assertNothingSent();
    }

    public function test_si_el_almacen_falla_no_revienta(): void
    {
        Http::fake(['*' => Http::response('', 500)]);

        $this->postJson('/api/track', ['tracking_number' => 'TBA123'])
            ->assertStatus(503)
            ->assertJsonPath('available', false);
    }

    public function test_hace_falta_un_numero(): void
    {
        Http::fake();

        $this->postJson('/api/track', ['tracking_number' => ''])
            ->assertStatus(422)
            ->assertJsonValidationErrors('tracking_number');

        Http::assertNothingSent();
    }
}
