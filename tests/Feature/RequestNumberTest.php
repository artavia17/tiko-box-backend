<?php

namespace Tests\Feature;

use App\Models\Package;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * El número de solicitud, anotado o corregido después.
 *
 * Es el dato con el que la gente pregunta por su paquete, y casi nunca
 * está cuando la caja se registra.
 */
class RequestNumberTest extends TestCase
{
    use RefreshDatabase;

    private function staff(string $rol = 'empleado'): string
    {
        return User::factory()->create(['role' => $rol, 'email_verified_at' => now()])
            ->createToken('tikabox', ['staff'])->plainTextToken;
    }

    private function paquete(array $extra = []): Package
    {
        $cliente = User::factory()->create(['role' => 'cliente', 'email_verified_at' => now()]);

        return Package::create(array_merge([
            'user_id' => $cliente->id,
            'tracking_number' => 'TBA123456',
            'request_number' => null,
            'weight_lb' => 1,
            'price_per_pound' => 6.5,
            'total' => 6.5,
            'status' => 'bodega',
            'received_at' => now(),
            'processed_at' => now(),
        ], $extra));
    }

    public function test_se_anota_cuando_llega_el_numero(): void
    {
        $paquete = $this->paquete();

        $this->withToken($this->staff())
            ->patchJson("/api/staff/packages/{$paquete->id}/request-number", [
                'request_number' => ' SH188680 ',
            ])
            ->assertOk()
            ->assertJsonPath('data.request_number', 'SH188680');

        $this->assertSame('SH188680', $paquete->fresh()->request_number);
    }

    public function test_se_corrige_uno_mal_copiado(): void
    {
        $paquete = $this->paquete(['request_number' => 'SH111111']);

        $this->withToken($this->staff())
            ->patchJson("/api/staff/packages/{$paquete->id}/request-number", [
                'request_number' => 'SH222222',
            ])
            ->assertOk();

        $this->assertSame('SH222222', $paquete->fresh()->request_number);
    }

    /** Vaciarlo es válido: se anotó el de otra caja y hay que dejarlo limpio. */
    public function test_se_puede_dejar_en_blanco(): void
    {
        $paquete = $this->paquete(['request_number' => 'SH111111']);

        $this->withToken($this->staff())
            ->patchJson("/api/staff/packages/{$paquete->id}/request-number", [
                'request_number' => '',
            ])
            ->assertOk()
            ->assertJsonPath('data.request_number', null);

        $this->assertNull($paquete->fresh()->request_number);
    }

    /**
     * Incluso después de entregar.
     *
     * El número no toca la plata ni el recorrido, y a veces es justo
     * después de entregar cuando hay que buscar la caja por él.
     */
    public function test_tambien_en_uno_ya_entregado(): void
    {
        $paquete = $this->paquete(['status' => 'entregado', 'delivered_at' => now()]);

        $this->withToken($this->staff())
            ->patchJson("/api/staff/packages/{$paquete->id}/request-number", [
                'request_number' => 'SH999999',
            ])
            ->assertOk();
    }

    public function test_un_cliente_no_puede_tocarlo(): void
    {
        $paquete = $this->paquete();
        $intruso = User::factory()->create(['role' => 'cliente', 'email_verified_at' => now()]);

        $this->withToken($intruso->createToken('tikabox', ['*'])->plainTextToken)
            ->patchJson("/api/staff/packages/{$paquete->id}/request-number", [
                'request_number' => 'SH000000',
            ])
            ->assertForbidden();

        $this->assertNull($paquete->fresh()->request_number);
    }

    public function test_no_acepta_cualquier_largo(): void
    {
        $paquete = $this->paquete();

        $this->withToken($this->staff())
            ->patchJson("/api/staff/packages/{$paquete->id}/request-number", [
                'request_number' => str_repeat('X', 61),
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.request_number.0', 'El número de solicitud es muy largo.');
    }
}
