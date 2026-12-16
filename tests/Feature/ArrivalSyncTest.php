<?php

namespace Tests\Feature;

use App\Models\Package;
use App\Models\Prealert;
use App\Models\Setting;
use App\Models\User;
use App\Services\MiamiWarehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Llegadas avisadas por el almacén de Miami.
 *
 * Lo que se cuida acá es que una caja que llegó deje de ser prealerta sin
 * convertirse en una venta: existe para el cliente, pero sin peso ni monto
 * no tiene nada que hacer en finanzas.
 */
class ArrivalSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        config(['tikabox.logistics.job_token' => 'secreto']);
    }

    private const LLEGO = <<<'HTML'
        <div class="alert alert-success33" role="alert"><b>Paquete recibido en almacen:</b> TBA123 -
            <strong>Fecha:</strong> 12/07/2026 10:59 AM</strong></div>
        <div class="alert alert-success33" role="alert"><strong>Estatus:</strong> TRANSITO A DESTINO</div>
        HTML;

    private const NO_LLEGO = '<div class="alert alert-danger" role="alert">Paquete no disponible.</div>';

    private function prealert(string $tracking = 'TBA123'): Prealert
    {
        return Prealert::create([
            'user_id' => User::factory()->create(['role' => 'cliente'])->id,
            'tracking_number' => $tracking,
            'origin' => 'Miami',
            'status' => 'pendiente',
        ]);
    }

    private function staff(string $role = 'empleado'): User
    {
        $user = User::factory()->create(['role' => $role]);

        $this->actingAs($user);
        $user->withAccessToken($user->createToken('test', ['staff'])->accessToken);

        return $user;
    }

    public function test_una_caja_que_llego_deja_de_ser_prealerta_y_pasa_a_paquete(): void
    {
        Http::fake(['*' => Http::response(self::LLEGO)]);

        $prealert = $this->prealert();

        $this->postJson('/api/jobs/sync-arrivals?token=secreto')
            ->assertOk()
            ->assertExactJson(['ok' => true]);

        $this->assertSame('recibido', $prealert->fresh()->status);

        $package = Package::where('tracking_number', 'TBA123')->sole();

        $this->assertSame($prealert->user_id, $package->user_id);
        $this->assertSame('recibido', $package->status);
        $this->assertNull($package->processed_at, 'La caja llegó, pero nadie la ha pesado.');
        $this->assertSame(0.0, $package->total);
        // La fecha es la del almacén, no la de la corrida.
        $this->assertSame('2026-12-07', $package->received_at->toDateString());
    }

    public function test_una_caja_que_no_llego_se_queda_esperando(): void
    {
        Http::fake(['*' => Http::response(self::NO_LLEGO)]);

        $prealert = $this->prealert();

        $this->postJson('/api/jobs/sync-arrivals?token=secreto')->assertOk();

        $this->assertSame('pendiente', $prealert->fresh()->status);
        $this->assertSame(0, Package::count());
    }

    public function test_el_endpoint_publico_no_devuelve_datos_del_negocio(): void
    {
        Http::fake(['*' => Http::response(self::LLEGO)]);

        $this->prealert();

        $response = $this->postJson('/api/jobs/sync-arrivals?token=secreto');

        // Solo si corrió: ni cuántas revisó, ni cuáles, ni de quién son.
        $response->assertOk()->assertExactJson(['ok' => true]);
    }

    public function test_sin_la_clave_el_endpoint_no_existe(): void
    {
        Http::fake(['*' => Http::response(self::LLEGO)]);

        $prealert = $this->prealert();

        $this->postJson('/api/jobs/sync-arrivals')->assertNotFound();
        $this->postJson('/api/jobs/sync-arrivals?token=otra')->assertNotFound();

        $this->assertSame('pendiente', $prealert->fresh()->status);
    }

    public function test_sin_clave_configurada_el_endpoint_queda_cerrado(): void
    {
        config(['tikabox.logistics.job_token' => '']);

        $this->postJson('/api/jobs/sync-arrivals')->assertNotFound();
        $this->postJson('/api/jobs/sync-arrivals?token=')->assertNotFound();
    }

    public function test_apagado_desde_administracion_el_reloj_no_consulta(): void
    {
        Http::fake(['*' => Http::response(self::LLEGO)]);

        Setting::updateOrCreate(['key' => 'logistics_sync_enabled'], ['value' => '0']);

        $prealert = $this->prealert();

        // Error y no un "todo bien" callado: así el cron avisa en vez de
        // dejar la sincronización apagada meses sin que nadie se entere.
        $this->postJson('/api/jobs/sync-arrivals?token=secreto')
            ->assertStatus(503)
            ->assertJsonPath('ok', false)
            ->assertJsonStructure(['ok', 'error']);

        $this->assertSame('pendiente', $prealert->fresh()->status);
        Http::assertNothingSent();
    }

    /**
     * El interruptor apaga la conexión con 305 entera, no solo el reloj.
     *
     * Lo que queda cuando está apagada es anotar las llegadas a mano, que
     * no sale a preguntarle nada al almacén.
     */
    public function test_apagada_la_consulta_tampoco_se_puede_correr_a_mano(): void
    {
        Http::fake(['*' => Http::response(self::LLEGO)]);

        Setting::updateOrCreate(['key' => 'logistics_sync_enabled'], ['value' => '0']);

        $prealert = $this->prealert();
        $this->staff('admin');

        $this->postJson('/api/staff/arrivals/sync')
            ->assertStatus(422)
            ->assertJsonValidationErrors('sync');

        Http::assertNothingSent();
        $this->assertSame('pendiente', $prealert->fresh()->status);
    }

    public function test_apagada_la_consulta_se_sigue_anotando_a_mano(): void
    {
        Setting::updateOrCreate(['key' => 'logistics_sync_enabled'], ['value' => '0']);

        $prealert = $this->prealert();
        $this->staff('empleado');

        // No pasa por 305: el almacén lo vio allá y lo anota él.
        $this->postJson('/api/staff/arrivals', ['tracking_number' => 'TBA123'])
            ->assertCreated();

        $this->assertSame('recibido', $prealert->fresh()->status);
        $this->assertNull(Package::where('tracking_number', 'TBA123')->sole()->processed_at);
    }

    public function test_encendida_de_nuevo_la_consulta_vuelve_a_correr(): void
    {
        Http::fake(['*' => Http::response(self::LLEGO)]);

        Setting::updateOrCreate(['key' => 'logistics_sync_enabled'], ['value' => '0']);

        $prealert = $this->prealert();
        $this->staff('admin');

        $this->putJson('/api/staff/settings', ['logistics_sync_enabled' => true])->assertOk();

        $this->postJson('/api/staff/arrivals/sync')
            ->assertOk()
            ->assertJsonPath('data.llegaron', 1);

        $this->assertSame('recibido', $prealert->fresh()->status);
    }

    public function test_el_almacen_del_cliente_no_puede_correr_la_sincronizacion(): void
    {
        $this->staff('empleado');

        $this->postJson('/api/staff/arrivals/sync')->assertForbidden();
    }

    public function test_el_paquete_sin_pesar_no_entra_en_finanzas(): void
    {
        Http::fake(['*' => Http::response(self::LLEGO)]);

        $this->prealert();
        $this->postJson('/api/jobs/sync-arrivals?token=secreto')->assertOk();

        $this->staff('admin');

        $this->getJson('/api/staff/finances?year=2026&month=12')
            ->assertOk()
            ->assertJsonPath('data.totals.packages', 0)
            ->assertJsonCount(0, 'data.rows');
    }

    public function test_registrar_el_paquete_completa_el_que_ya_habia_llegado(): void
    {
        Http::fake(['*' => Http::response(self::LLEGO)]);

        $prealert = $this->prealert();
        $this->postJson('/api/jobs/sync-arrivals?token=secreto')->assertOk();

        $this->staff('empleado');

        $this->postJson('/api/staff/packages', [
            'customer_id' => $prealert->user_id,
            'tracking_number' => 'TBA123',
            'weight_lb' => 3,
        ])->assertCreated()->assertJsonPath('data.processed', true);

        // Uno solo, no dos: se completó el que estaba.
        $package = Package::where('tracking_number', 'TBA123')->sole();

        $this->assertNotNull($package->processed_at);
        $this->assertSame(3.0, $package->weight_lb);
        $this->assertSame(19.5, $package->total);
        // La llegada la puso el almacén de Miami y no se pisa.
        $this->assertSame('2026-12-07', $package->received_at->toDateString());
    }

    public function test_el_almacen_anota_a_mano_una_caja_prealertada(): void
    {
        $prealert = $this->prealert();
        $this->staff('empleado');

        $this->postJson('/api/staff/arrivals', ['tracking_number' => 'tba123'])
            ->assertCreated();

        $package = Package::where('tracking_number', 'TBA123')->sole();

        // El dueño sale de la prealerta: no hubo que preguntarlo.
        $this->assertSame($prealert->user_id, $package->user_id);
        $this->assertNull($package->processed_at);
        $this->assertSame('recibido', $prealert->fresh()->status);
    }

    public function test_sin_prealerta_hay_que_decir_de_quien_es_la_caja(): void
    {
        $this->staff('empleado');

        $this->postJson('/api/staff/arrivals', ['tracking_number' => 'SUELTA-1'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('customer_id');

        $customer = User::factory()->create(['role' => 'cliente']);

        $this->postJson('/api/staff/arrivals', [
            'tracking_number' => 'SUELTA-1',
            'customer_id' => $customer->id,
        ])->assertCreated();

        $this->assertSame(
            $customer->id,
            Package::where('tracking_number', 'SUELTA-1')->sole()->user_id,
        );
    }

    public function test_la_pantalla_pregunta_por_el_rastreo_antes_de_pedir_datos(): void
    {
        $prealert = $this->prealert();
        $this->staff('empleado');

        $this->getJson('/api/staff/arrivals/lookup?tracking_number=tba123')
            ->assertOk()
            ->assertJsonPath('data.package', null)
            ->assertJsonPath('data.prealert.customer.id', $prealert->user_id);
    }

    public function test_una_caja_ya_registrada_no_se_duplica(): void
    {
        $prealert = $this->prealert();
        $this->staff('empleado');

        $this->postJson('/api/staff/arrivals', ['tracking_number' => 'TBA123'])->assertCreated();
        $this->postJson('/api/staff/arrivals', ['tracking_number' => 'TBA123'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('tracking_number');

        $this->assertSame(1, Package::where('tracking_number', 'TBA123')->count());
    }

    public function test_una_prealerta_ya_rastreada_no_se_vuelve_a_consultar(): void
    {
        Http::fake(['*' => Http::response(self::LLEGO)]);

        $prealert = $this->prealert();
        $prealert->update(['status' => 'recibido']);

        $this->postJson('/api/jobs/sync-arrivals?token=secreto')->assertOk();

        // Ni se le preguntó al almacén: ya no estaba pendiente.
        Http::assertNothingSent();
        $this->assertSame(0, Package::count());
    }

    public function test_si_el_almacen_ya_lo_registro_a_mano_no_se_duplica(): void
    {
        Http::fake(['*' => Http::response(self::LLEGO)]);

        $prealert = $this->prealert();

        // Alguien lo registró antes de que corriera el reloj.
        Package::create([
            'user_id' => $prealert->user_id,
            'tracking_number' => 'TBA123',
            'weight_lb' => 2,
            'price_per_pound' => 6.5,
            'total' => 13,
            'exchange_rate' => 466,
            'status' => 'bodega',
            'received_at' => now(),
            'processed_at' => now(),
        ]);

        $this->postJson('/api/jobs/sync-arrivals?token=secreto')->assertOk();

        // Un solo paquete, y el que ya estaba no se tocó.
        $package = Package::where('tracking_number', 'TBA123')->sole();
        $this->assertSame('bodega', $package->status);
        $this->assertNotNull($package->processed_at);
        $this->assertSame(13.0, $package->total);

        // Y la prealerta se cierra igual: la caja está registrada.
        $this->assertSame('recibido', $prealert->fresh()->status);
    }

    public function test_correr_el_reloj_dos_veces_seguidas_no_duplica_nada(): void
    {
        Http::fake(['*' => Http::response(self::LLEGO)]);

        $this->prealert();

        $this->postJson('/api/jobs/sync-arrivals?token=secreto')->assertOk();
        $this->postJson('/api/jobs/sync-arrivals?token=secreto')->assertOk();

        $this->assertSame(1, Package::where('tracking_number', 'TBA123')->count());
    }

    public function test_registrar_dos_veces_el_mismo_rastreo_sigue_rechazandose(): void
    {
        Http::fake(['*' => Http::response(self::LLEGO)]);

        $prealert = $this->prealert();
        $this->postJson('/api/jobs/sync-arrivals?token=secreto')->assertOk();

        $this->staff('empleado');

        $alta = [
            'customer_id' => $prealert->user_id,
            'tracking_number' => 'TBA123',
            'weight_lb' => 3,
        ];

        // La primera completa el que llegó; la segunda ya es un duplicado.
        $this->postJson('/api/staff/packages', $alta)->assertCreated();
        $this->postJson('/api/staff/packages', $alta)
            ->assertStatus(422)
            ->assertJsonValidationErrors('tracking_number');

        $this->assertSame(1, Package::where('tracking_number', 'TBA123')->count());
    }

    public function test_el_mismo_rastreo_en_dos_clientes_no_se_pisa(): void
    {
        Http::fake(['*' => Http::response(self::LLEGO)]);

        // Pasa de verdad: dos personas compran lo mismo y el proveedor
        // reusa el número. La base lo permite por cliente, así que cada
        // quien tiene que terminar con su caja.
        $uno = $this->prealert();
        $otro = Prealert::create([
            'user_id' => User::factory()->create(['role' => 'cliente'])->id,
            'tracking_number' => 'TBA123',
            'origin' => 'Miami',
            'status' => 'pendiente',
        ]);

        $this->postJson('/api/jobs/sync-arrivals?token=secreto')->assertOk();

        $this->assertSame(2, Package::where('tracking_number', 'TBA123')->count());
        $this->assertSame('recibido', $uno->fresh()->status);
        $this->assertSame('recibido', $otro->fresh()->status);
    }

    /**
     * Al cliente la prealerta le desaparece cuando ya es paquete.
     *
     * Si no, el mismo envío le aparece en dos pantallas, y en Prealertas ya
     * no puede hacer nada con él.
     */
    public function test_la_prealerta_sale_del_listado_del_cliente_al_llegar(): void
    {
        Http::fake(['*' => Http::response(self::LLEGO)]);

        $prealert = $this->prealert();
        $customer = $prealert->user;

        $this->actingAs($customer);
        $customer->withAccessToken($customer->createToken('t', ['*'])->accessToken);

        // Antes de llegar, el cliente la ve: es lo que está esperando.
        $this->getJson('/api/prealerts')->assertOk()->assertJsonCount(1, 'data');

        $this->postJson('/api/jobs/sync-arrivals?token=secreto')->assertOk();

        // Ya llegó: ahora vive en Paquetes y no en Prealertas.
        $this->actingAs($customer);
        $this->getJson('/api/prealerts')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/packages')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_el_almacen_si_sigue_viendo_las_prealertas_ya_recibidas(): void
    {
        Http::fake(['*' => Http::response(self::LLEGO)]);

        $this->prealert();
        $this->postJson('/api/jobs/sync-arrivals?token=secreto')->assertOk();

        $this->staff('empleado');

        // El almacén las necesita para rastrear qué pasó con cada aviso.
        $this->getJson('/api/staff/prealerts?status=recibido')
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function test_un_paquete_sin_pesar_no_tiene_factura_que_pagar(): void
    {
        Http::fake(['*' => Http::response(self::LLEGO)]);

        $prealert = $this->prealert();
        $this->postJson('/api/jobs/sync-arrivals?token=secreto')->assertOk();

        $package = Package::where('tracking_number', 'TBA123')->sole();
        $customer = $prealert->user;

        $this->actingAs($customer);
        $customer->withAccessToken($customer->createToken('t', ['*'])->accessToken);

        // El monto es cero de relleno: mandarlo a pagar sería cobrarle nada.
        $this->postJson("/api/packages/{$package->id}/payments", [
            'method' => 'Efectivo',
            'reference' => '123',
            'paid_on' => now()->toDateString(),
        ])->assertStatus(422)->assertJsonValidationErrors('package');
    }

    public function test_el_almacen_registra_con_el_estado_que_corresponde(): void
    {
        $customer = User::factory()->create(['role' => 'cliente']);
        $this->staff('empleado');

        // Una caja anotada tarde puede ir ya en camino.
        $this->postJson('/api/staff/packages', [
            'customer_id' => $customer->id,
            'tracking_number' => 'TARDE-1',
            'weight_lb' => 2,
            'status' => 'en_transito',
        ])->assertCreated()->assertJsonPath('data.status', 'en_transito');

        // Sin decir nada, entra por el principio del recorrido.
        $this->postJson('/api/staff/packages', [
            'customer_id' => $customer->id,
            'tracking_number' => 'NORMAL-1',
            'weight_lb' => 2,
        ])->assertCreated()->assertJsonPath('data.status', 'recibido');

        // Entregado no, que eso exige firma.
        $this->postJson('/api/staff/packages', [
            'customer_id' => $customer->id,
            'tracking_number' => 'FIRMA-1',
            'weight_lb' => 2,
            'status' => 'entregado',
        ])->assertStatus(422)->assertJsonValidationErrors('status');
    }

    public function test_un_paquete_sin_pesar_no_se_puede_entregar(): void
    {
        Http::fake(['*' => Http::response(self::LLEGO)]);

        $this->prealert();
        $this->postJson('/api/jobs/sync-arrivals?token=secreto')->assertOk();

        $package = Package::where('tracking_number', 'TBA123')->sole();
        $this->staff('empleado');

        // Entregarlo sin pesar sería cobrarle cero y regalar el envío.
        $this->postJson("/api/staff/packages/{$package->id}/deliver", [
            'delivered_to_name' => 'Quien sea',
            'signature' => UploadedFile::fake()->image('firma.png'),
        ])->assertStatus(422)->assertJsonValidationErrors('status');

        $this->assertSame('recibido', $package->fresh()->status);
    }

    public function test_solo_se_lee_la_linea_de_recibido_en_almacen(): void
    {
        $warehouse = app(MiamiWarehouse::class);

        // Entregado y con peso, pero nunca recibido: no llegó a nuestro
        // almacén, y los demás bloques no deben confundirse con ese.
        $otros = '<div><b>Paquete entregado:</b> X - <strong>Fecha:</strong> 12/12/2026 01:10 AM</div>'.
            '<div><strong>Peso:</strong>0.95 Lb</div>';

        $this->assertNull($warehouse->parseArrival($otros));
        $this->assertNull($warehouse->parseArrival(self::NO_LLEGO));
        $this->assertNotNull($warehouse->parseArrival(self::LLEGO));
    }

    public function test_el_rotulo_aguanta_que_le_cambien_las_etiquetas(): void
    {
        $warehouse = app(MiamiWarehouse::class);

        // Mismo texto, otra maquetación y con acento: les cambia solo.
        $otro = '<p><span>Paquete recibido en almacén :</span> TBA9 — Fecha : 12/07/2026 10:59 AM</p>';

        $this->assertSame(
            '2026-12-07',
            $warehouse->parseArrival($otro)?->toDateString(),
        );
    }
}
