<?php

namespace Tests\Feature;

use App\Models\Package;
use App\Models\Prealert;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * El basurero.
 *
 * Lo que se cuida acá es que nada se pierda y que no se pueda borrar lo
 * que ya es plata: una caja pesada tiene monto, y un monto se anula con su
 * motivo, no se hace desaparecer.
 */
class TrashTest extends TestCase
{
    use RefreshDatabase;

    private function staff(string $rol = 'admin'): string
    {
        $user = User::factory()->create(['role' => $rol, 'email_verified_at' => now()]);

        return $user->createToken('tikabox', ['staff'])->plainTextToken;
    }

    private function cliente(): User
    {
        return User::factory()->create(['role' => 'cliente', 'email_verified_at' => now()]);
    }

    private function paquete(User $dueño, array $extra = []): Package
    {
        return Package::create(array_merge([
            'user_id' => $dueño->id,
            'tracking_number' => 'TB'.fake()->unique()->numerify('########'),
            'request_number' => fake()->unique()->numerify('R#####'),
            'weight_lb' => 0,
            'price_per_pound' => 0,
            'total' => 0,
            'status' => 'recibido',
            'received_at' => now(),
            'processed_at' => null,
        ], $extra));
    }

    private function prealerta(User $dueño): Prealert
    {
        return Prealert::create([
            'user_id' => $dueño->id,
            'tracking_number' => 'PA'.fake()->unique()->numerify('######'),
            'courier' => 'Amazon',
            'status' => 'pendiente',
        ]);
    }

    public function test_una_caja_sin_pesar_se_puede_eliminar_y_devolver(): void
    {
        $token = $this->staff();
        $paquete = $this->paquete($this->cliente());

        $this->withToken($token)->deleteJson("/api/staff/packages/{$paquete->id}")->assertOk();

        // No está borrada de la base, solo escondida.
        $this->assertSoftDeleted('packages', ['id' => $paquete->id]);
        $this->assertNotNull(Package::withTrashed()->find($paquete->id)->deleted_by);

        // Y desapareció de la lista del almacén.
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/staff/packages')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->app['auth']->forgetGuards();
        $this->withToken($token)
            ->postJson('/api/staff/trash/restore', ['type' => 'paquete', 'id' => $paquete->id])
            ->assertOk();

        $this->assertNotSoftDeleted('packages', ['id' => $paquete->id]);
        $this->assertNull(Package::find($paquete->id)->deleted_by);
    }

    public function test_un_paquete_ya_pesado_no_se_elimina(): void
    {
        $token = $this->staff();
        $paquete = $this->paquete($this->cliente(), [
            'weight_lb' => 2,
            'price_per_pound' => 6.5,
            'total' => 13,
            'processed_at' => now(),
        ]);

        $this->withToken($token)->deleteJson("/api/staff/packages/{$paquete->id}")
            ->assertStatus(422)
            ->assertJsonPath('errors.status.0', 'Este paquete ya está pesado y cobrado. Para que deje de contar, anulalo desde Finanzas.');

        $this->assertNotSoftDeleted('packages', ['id' => $paquete->id]);
    }

    public function test_una_prealerta_se_elimina_y_se_devuelve_entera(): void
    {
        $token = $this->staff();
        $prealerta = $this->prealerta($this->cliente());

        $this->withToken($token)->deleteJson("/api/staff/prealerts/{$prealerta->id}")->assertOk();
        $this->assertSoftDeleted('prealerts', ['id' => $prealerta->id]);

        // Fuera de la lista del almacén y de la del cliente.
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/staff/prealerts')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->app['auth']->forgetGuards();
        $this->withToken($token)
            ->postJson('/api/staff/trash/restore', ['type' => 'prealerta', 'id' => $prealerta->id])
            ->assertOk();

        $this->assertNotSoftDeleted('prealerts', ['id' => $prealerta->id]);
    }

    public function test_el_basurero_junta_lo_borrado_y_lo_anulado(): void
    {
        $token = $this->staff();
        $cliente = $this->cliente();

        $borrado = $this->paquete($cliente);
        $borrado->delete();

        $prealerta = $this->prealerta($cliente);
        $prealerta->delete();

        $anulado = $this->paquete($cliente, [
            'weight_lb' => 1, 'price_per_pound' => 6.5, 'total' => 6.5,
            'processed_at' => now(), 'voided_at' => now(), 'void_reason' => 'Devuelto',
        ]);

        // Y uno sano, que no tiene nada que hacer acá.
        $this->paquete($cliente);

        $respuesta = $this->withToken($token)->getJson('/api/staff/trash')->assertOk();

        $respuesta->assertJsonPath('meta.paquetes', 1)
            ->assertJsonPath('meta.prealertas', 1)
            ->assertJsonPath('meta.anulados', 1)
            ->assertJsonCount(3, 'data');

        $tipos = collect($respuesta->json('data'))->pluck('type')->sort()->values()->all();
        $this->assertSame(['anulado', 'paquete', 'prealerta'], $tipos);

        $this->assertContains($anulado->id, collect($respuesta->json('data'))->pluck('id')->all());
    }

    public function test_desanular_devuelve_la_venta_a_los_totales(): void
    {
        $token = $this->staff();
        $paquete = $this->paquete($this->cliente(), [
            'weight_lb' => 1, 'price_per_pound' => 6.5, 'total' => 6.5,
            'processed_at' => now(), 'voided_at' => now(), 'void_reason' => 'Devuelto',
        ]);

        $this->withToken($token)
            ->postJson('/api/staff/trash/restore', ['type' => 'anulado', 'id' => $paquete->id])
            ->assertOk();

        $paquete->refresh();
        $this->assertNull($paquete->voided_at);
        $this->assertNull($paquete->void_reason);
    }

    public function test_el_basurero_es_de_administracion(): void
    {
        $token = $this->staff('empleado');

        $this->withToken($token)->getJson('/api/staff/trash')->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->withToken($token)
            ->postJson('/api/staff/trash/restore', ['type' => 'paquete', 'id' => 1])
            ->assertForbidden();
    }

    /** Borrar la prealerta no se lleva la factura que subió el cliente. */
    public function test_la_factura_sobrevive_al_borrado(): void
    {
        $cliente = $this->cliente();
        $prealerta = $this->prealerta($cliente);
        $prealerta->forceFill(['invoice_path' => 'facturas/prueba.pdf'])->save();

        $this->actingAs($cliente)->deleteJson("/api/prealerts/{$prealerta->id}")->assertOk();

        $this->assertSame(
            'facturas/prueba.pdf',
            Prealert::withTrashed()->find($prealerta->id)->invoice_path,
        );
    }
}
