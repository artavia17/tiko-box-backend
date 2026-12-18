<?php

namespace Tests\Feature;

use App\Models\Package;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Que el total diga lo mismo que la lista que tiene encima.
 *
 * Un resumen que no se mueve al filtrar es peor que no tener resumen: el
 * cliente filtra "En bodega", lee el total de todo y cree que debe eso.
 */
class FilteredTotalsTest extends TestCase
{
    use RefreshDatabase;

    private function paquete(User $dueño, string $estado, float $monto, array $extra = []): Package
    {
        return Package::create(array_merge([
            'user_id' => $dueño->id,
            'tracking_number' => 'TB'.fake()->unique()->numerify('########'),
            'request_number' => fake()->unique()->numerify('R#####'),
            'weight_lb' => 1,
            'price_per_pound' => $monto,
            'total' => $monto,
            'status' => $estado,
            'received_at' => now(),
            'processed_at' => now(),
        ], $extra));
    }

    public function test_el_total_del_cliente_sigue_al_filtro(): void
    {
        $cliente = User::factory()->create(['role' => 'cliente', 'email_verified_at' => now()]);

        $this->paquete($cliente, 'bodega', 10);
        $this->paquete($cliente, 'en_ruta', 40);
        // Entregado ya está pagado y nunca suma.
        $this->paquete($cliente, 'entregado', 100, ['delivered_at' => now()]);
        // Anulado no se le cobra a nadie.
        $this->paquete($cliente, 'bodega', 999, ['voided_at' => now()]);

        $todos = $this->actingAs($cliente)->getJson('/api/packages');
        $todos->assertOk()->assertJsonPath('meta.pending_total', 50);
        $todos->assertJsonPath('meta.pending_count', 2);

        // El filtro del ejemplo: en bodega hay 10, no 50.
        $bodega = $this->actingAs($cliente)->getJson('/api/packages?status=bodega');
        $bodega->assertOk()->assertJsonPath('meta.pending_total', 10);
        $bodega->assertJsonPath('meta.pending_count', 1);

        $ruta = $this->actingAs($cliente)->getJson('/api/packages?status=en_ruta');
        $ruta->assertJsonPath('meta.pending_total', 40);

        // Entregado no se debe: el total es cero aunque la lista traiga uno.
        $entregado = $this->actingAs($cliente)->getJson('/api/packages?status=entregado');
        $entregado->assertJsonPath('meta.pending_total', 0);
        $entregado->assertJsonCount(1, 'data');
    }

    public function test_el_total_del_cliente_sigue_a_la_busqueda(): void
    {
        $cliente = User::factory()->create(['role' => 'cliente', 'email_verified_at' => now()]);

        $this->paquete($cliente, 'bodega', 10, ['tracking_number' => 'BUSCAME1']);
        $this->paquete($cliente, 'bodega', 40, ['tracking_number' => 'OTRO2']);

        $this->actingAs($cliente)->getJson('/api/packages?search=BUSCAME')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.pending_total', 10);
    }

    /** El letrero de la papelera señala a la papelera, filtre lo que filtre. */
    public function test_el_chip_de_anulados_se_ve_aunque_haya_un_filtro_puesto(): void
    {
        $cliente = User::factory()->create(['role' => 'cliente', 'email_verified_at' => now()]);

        $this->paquete($cliente, 'bodega', 10);
        $this->paquete($cliente, 'en_ruta', 20, ['voided_at' => now()]);

        $this->actingAs($cliente)->getJson('/api/packages?status=bodega')
            ->assertOk()
            ->assertJsonPath('meta.voided_total', 1);
    }

    public function test_una_venta_anulada_no_entra_en_las_cifras_del_panel(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'email_verified_at' => now()]);
        $cliente = User::factory()->create(['role' => 'cliente', 'email_verified_at' => now()]);

        $this->paquete($cliente, 'entregado', 30, ['delivered_at' => now()]);
        $this->paquete($cliente, 'entregado', 999, ['delivered_at' => now(), 'voided_at' => now()]);
        $this->paquete($cliente, 'bodega', 15);
        $this->paquete($cliente, 'bodega', 777, ['voided_at' => now()]);

        $this->actingAs($admin)
            ->withToken($admin->createToken('tikabox', ['staff'])->plainTextToken)
            ->getJson('/api/staff/stats')
            ->assertOk()
            ->assertJsonPath('data.revenue.collected', 30)
            ->assertJsonPath('data.revenue.packages', 1)
            ->assertJsonPath('data.revenue.pending', 15)
            ->assertJsonPath('data.packages.bodega', 1)
            ->assertJsonPath('data.packages.entregado', 1);
    }
}
