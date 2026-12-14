<?php

namespace Tests\Feature;

use App\Models\Package;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Finanzas: costo, venta y ganancia por paquete.
 *
 * Lo que se cuida acá es que los números sean los del momento en que pasó
 * cada cosa, y no se recalculen con las tarifas de hoy.
 */
class FinanceTest extends TestCase
{
    use RefreshDatabase;

    private function signIn(string $role): User
    {
        $user = User::factory()->create(['role' => $role]);

        $this->actingAs($user);
        $user->withAccessToken($user->createToken('test', ['staff'])->accessToken);

        return $user;
    }

    private function package(array $overrides = []): Package
    {
        return Package::create(array_merge([
            'user_id' => User::factory()->create(['role' => 'cliente'])->id,
            'tracking_number' => 'TBA'.fake()->unique()->numerify('#########'),
            'weight_lb' => 10,
            'price_per_pound' => 6.5,
            'total' => 65,
            'cost' => 34.90,
            'exchange_rate' => 466,
            'status' => 'recibido',
            'received_at' => now(),
            // Pesado y cobrado: una caja sin procesar no es una venta y
            // finanzas no la mira.
            'processed_at' => now(),
        ], $overrides));
    }

    public function test_calcula_costo_venta_y_ganancia_por_paquete(): void
    {
        $this->signIn('admin');
        $this->package();

        $response = $this->getJson('/api/staff/finances');

        $response->assertOk();
        $row = $response->json('data.rows.0');

        $this->assertEqualsWithDelta(34.90, $row['cost'], 0.001);
        $this->assertEqualsWithDelta(65.00, $row['revenue'], 0.001);
        $this->assertEqualsWithDelta(30.10, $row['profit'], 0.001);

        // En colones, al cambio que tenía ese paquete.
        $this->assertEqualsWithDelta(34.90 * 466, $row['cost_crc'], 0.01);
        $this->assertEqualsWithDelta(30.10 * 466, $row['profit_crc'], 0.01);
    }

    public function test_los_totales_suman_lo_que_muestran_las_filas(): void
    {
        $this->signIn('admin');
        $this->package();
        $this->package(['weight_lb' => 2, 'total' => 13, 'cost' => 6.98]);

        $totals = $this->getJson('/api/staff/finances')->json('data.totals');

        $this->assertSame(2, $totals['packages']);
        $this->assertEqualsWithDelta(41.88, $totals['cost'], 0.001);
        $this->assertEqualsWithDelta(78.00, $totals['revenue'], 0.001);
        $this->assertEqualsWithDelta(36.12, $totals['profit'], 0.001);
    }

    public function test_un_paquete_sin_costo_queda_pendiente_y_fuera_de_los_totales(): void
    {
        $this->signIn('admin');
        $this->package();
        $this->package(['cost' => null]);

        $report = $this->getJson('/api/staff/finances')->json('data');

        $sinCosto = collect($report['rows'])->firstWhere('cost', null);

        $this->assertNotNull($sinCosto, 'La fila tiene que aparecer igual.');
        $this->assertNull($sinCosto['profit'], 'Sin costo no hay ganancia que mostrar.');
        $this->assertSame(1, $report['pending']);

        // Lo vendido se sabe siempre, así que los dos paquetes cuentan: antes
        // el total se quedaba en cero mientras nadie hubiera costeado nada, y
        // eso se leía como que no se había vendido.
        $this->assertSame(2, $report['totals']['packages']);
        $this->assertEqualsWithDelta(130.00, $report['totals']['revenue'], 0.001);

        // El costo y la ganancia solo cuentan lo costeado: sumar una venta
        // sin su costo daría una ganancia inflada.
        $this->assertSame(1, $report['totals']['uncosted']);
        $this->assertEqualsWithDelta(34.90, $report['totals']['cost'], 0.001);
        $this->assertEqualsWithDelta(30.10, $report['totals']['profit'], 0.001);
    }

    public function test_el_costo_se_digita_al_registrar_y_no_se_inventa(): void
    {
        $this->signIn('admin');
        $customer = User::factory()->create(['role' => 'cliente']);

        // Sin costo: queda pendiente.
        $this->postJson('/api/staff/packages', [
            'customer_id' => $customer->id,
            'tracking_number' => 'TBA111',
            'weight_lb' => 10,
        ])->assertCreated();

        $this->assertNull(Package::where('tracking_number', 'TBA111')->first()->cost);

        // Con costo: se guarda tal cual lo digitaron.
        $this->postJson('/api/staff/packages', [
            'customer_id' => $customer->id,
            'tracking_number' => 'TBA222',
            'weight_lb' => 10,
            'cost' => 28.75,
        ])->assertCreated();

        $this->assertEqualsWithDelta(
            28.75,
            (float) Package::where('tracking_number', 'TBA222')->first()->cost,
            0.001,
        );
    }

    public function test_el_tipo_de_cambio_viejo_no_se_pisa_con_el_de_hoy(): void
    {
        $this->signIn('admin');
        $this->package(['exchange_rate' => 500]);

        config(['tikabox.exchange_rate' => 600]);

        $row = $this->getJson('/api/staff/finances')->json('data.rows.0');

        $this->assertEqualsWithDelta(500, $row['exchange_rate'], 0.01);
        $this->assertEqualsWithDelta(65 * 500, $row['revenue_crc'], 0.01);
    }

    public function test_se_puede_corregir_el_costo_con_la_factura_del_proveedor(): void
    {
        $this->signIn('admin');
        $package = $this->package();

        $response = $this->patchJson("/api/staff/finances/packages/{$package->id}", [
            'cost' => 40,
        ]);

        $response->assertOk();
        $this->assertEqualsWithDelta(25.00, $response->json('data.profit'), 0.001);
        $this->assertEqualsWithDelta(40.00, (float) $package->fresh()->cost, 0.001);
    }

    public function test_el_resumen_por_mes_agrupa_el_ano(): void
    {
        $this->signIn('admin');
        $this->package(['received_at' => now()->setMonth(9)->setDay(15)]);
        $this->package(['received_at' => now()->setMonth(9)->setDay(20)]);
        $this->package(['received_at' => now()->setMonth(10)->setDay(2)]);

        $months = $this->getJson('/api/staff/finances')->json('data.months');

        $this->assertCount(2, $months);
        $this->assertSame(2, $months[0]['packages']);
        $this->assertSame(1, $months[1]['packages']);
    }

    public function test_un_empleado_no_ve_las_finanzas(): void
    {
        $this->signIn('empleado');

        $this->getJson('/api/staff/finances')->assertForbidden();
    }

    public function test_el_tipo_de_cambio_se_digita_con_el_paquete(): void
    {
        $this->signIn('admin');
        $customer = User::factory()->create(['role' => 'cliente']);

        $this->postJson('/api/staff/packages', [
            'customer_id' => $customer->id,
            'tracking_number' => 'TBA777',
            'weight_lb' => 10,
            'cost' => 30,
            'exchange_rate' => 512.45,
        ])->assertCreated();

        $package = Package::where('tracking_number', 'TBA777')->first();

        $this->assertEqualsWithDelta(512.45, (float) $package->exchange_rate, 0.001);
    }

    public function test_sin_digitarlo_se_usa_el_cambio_configurado(): void
    {
        $this->signIn('admin');
        $customer = User::factory()->create(['role' => 'cliente']);

        $this->postJson('/api/staff/packages', [
            'customer_id' => $customer->id,
            'tracking_number' => 'TBA888',
            'weight_lb' => 10,
        ])->assertCreated();

        $this->assertEqualsWithDelta(
            (float) config('tikabox.exchange_rate'),
            (float) Package::where('tracking_number', 'TBA888')->first()->exchange_rate,
            0.001,
        );
    }

    public function test_se_puede_corregir_solo_el_tipo_de_cambio_sin_tocar_el_costo(): void
    {
        $this->signIn('admin');
        $package = $this->package(['cost' => 34.90, 'exchange_rate' => 466]);

        $response = $this->patchJson("/api/staff/finances/packages/{$package->id}", [
            'exchange_rate' => 520,
        ]);

        $response->assertOk();
        $this->assertEqualsWithDelta(520, $response->json('data.exchange_rate'), 0.001);
        // El costo sigue donde estaba.
        $this->assertEqualsWithDelta(34.90, (float) $package->fresh()->cost, 0.001);
        $this->assertEqualsWithDelta(30.10 * 520, $response->json('data.profit_crc'), 0.01);
    }

    public function test_se_puede_corregir_el_monto_de_venta(): void
    {
        $this->signIn('admin');
        $package = $this->package();

        $response = $this->patchJson("/api/staff/finances/packages/{$package->id}", [
            'total' => 50,
        ]);

        $response->assertOk();
        $this->assertEqualsWithDelta(50.00, $response->json('data.revenue'), 0.001);
        // Con costo de 34.90, la ganancia baja a 15.10.
        $this->assertEqualsWithDelta(15.10, $response->json('data.profit'), 0.001);

        // Queda guardado lo que daba la tarifa: es lo que el cliente ve
        // tachado y lo que imprime la factura.
        $this->assertEqualsWithDelta(65.00, (float) $package->fresh()->original_total, 0.001);
    }

    public function test_corregir_dos_veces_no_achica_el_descuento(): void
    {
        $this->signIn('admin');
        $package = $this->package();

        $this->patchJson("/api/staff/finances/packages/{$package->id}", ['total' => 50]);
        $this->patchJson("/api/staff/finances/packages/{$package->id}", ['total' => 45]);

        // La tarifa original sigue siendo la primera, no los 50 intermedios.
        $this->assertEqualsWithDelta(65.00, (float) $package->fresh()->original_total, 0.001);
    }

    public function test_volver_al_precio_de_lista_deja_de_ser_descuento(): void
    {
        $this->signIn('admin');
        $package = $this->package();

        $this->patchJson("/api/staff/finances/packages/{$package->id}", ['total' => 50]);
        $this->patchJson("/api/staff/finances/packages/{$package->id}", ['total' => 65]);

        $this->assertNull($package->fresh()->original_total);
    }

    public function test_una_venta_anulada_no_entra_en_los_totales(): void
    {
        $this->signIn('admin');
        $this->package();
        $anulado = $this->package();

        $this->postJson("/api/staff/finances/packages/{$anulado->id}/void", [
            'reason' => 'El paquete se perdió',
        ])->assertOk();

        $report = $this->getJson('/api/staff/finances')->json('data');

        $this->assertSame(1, $report['voided']);
        $this->assertSame(1, $report['totals']['packages']);
        $this->assertEqualsWithDelta(65.00, $report['totals']['revenue'], 0.001);
        $this->assertEqualsWithDelta(30.10, $report['totals']['profit'], 0.001);

        // La fila sigue existiendo: la caja tiene que poder explicarla.
        $fila = collect($report['rows'])->firstWhere('voided', true);
        $this->assertSame('El paquete se perdió', $fila['void_reason']);
    }

    public function test_se_puede_deshacer_una_anulacion(): void
    {
        $this->signIn('admin');
        $package = $this->package();

        $this->postJson("/api/staff/finances/packages/{$package->id}/void");
        $this->deleteJson("/api/staff/finances/packages/{$package->id}/void")->assertOk();

        $report = $this->getJson('/api/staff/finances')->json('data');

        $this->assertSame(0, $report['voided']);
        $this->assertSame(1, $report['totals']['packages']);
    }

    public function test_un_empleado_no_puede_anular_una_venta(): void
    {
        $admin = $this->signIn('admin');
        $package = $this->package();

        $employee = User::factory()->create(['role' => 'empleado']);
        $this->actingAs($employee);
        $employee->withAccessToken($employee->createToken('test', ['staff'])->accessToken);

        $this->postJson("/api/staff/finances/packages/{$package->id}/void")->assertForbidden();
        $this->assertNull($package->fresh()->voided_at);
        $this->assertNotNull($admin);
    }

    public function test_se_anota_quien_cobro_y_como_se_pago(): void
    {
        $this->signIn('admin');
        $package = $this->package();

        $response = $this->patchJson("/api/staff/finances/packages/{$package->id}", [
            'collected_by' => 'Henry',
            'payment_method' => 'Efectivo',
        ]);

        $response->assertOk();
        $response->assertJsonPath('data.collected_by', 'Henry');
        $response->assertJsonPath('data.payment_method', 'Efectivo');

        // Dejarlo en blanco lo borra, en vez de guardar una cadena vacía.
        $this->patchJson("/api/staff/finances/packages/{$package->id}", [
            'collected_by' => '  ',
        ])->assertJsonPath('data.collected_by', null);
    }

    /**
     * Cobrado sin saber cómo entró la plata no se puede cuadrar después.
     */
    public function test_decir_quien_cobro_obliga_a_decir_como_se_pago(): void
    {
        $this->signIn('admin');
        $package = $this->package();

        $this->patchJson("/api/staff/finances/packages/{$package->id}", [
            'collected_by' => 'Henry',
        ])->assertJsonValidationErrors('payment_method');
    }

    /** Lo que no está en la lista del almacén no se acepta. */
    public function test_una_forma_de_pago_inventada_se_rechaza(): void
    {
        $this->signIn('admin');
        $package = $this->package();

        $this->patchJson("/api/staff/finances/packages/{$package->id}", [
            'collected_by' => 'Henry',
            'payment_method' => 'Criptomonedas',
        ])->assertJsonValidationErrors('payment_method');
    }

    public function test_al_cliente_no_se_le_cobra_una_venta_anulada(): void
    {
        $admin = $this->signIn('admin');
        $customer = User::factory()->create(['role' => 'cliente']);

        $vigente = $this->package(['user_id' => $customer->id]);
        $anulado = $this->package(['user_id' => $customer->id]);

        $this->postJson("/api/staff/finances/packages/{$anulado->id}/void")->assertOk();

        // Ahora mira el propio cliente.
        $this->actingAs($customer);
        $customer->withAccessToken($customer->createToken('app', ['*'])->accessToken);

        $response = $this->getJson('/api/packages');

        $response->assertOk();
        // El anulado salió de la lista normal: ahora vive en la papelera.
        $response->assertJsonCount(1, 'data');
        $this->assertSame(1, $response->json('meta.voided_total'));

        // Y lo que importa: no se le cobra.
        $this->assertSame(1, $response->json('meta.pending_count'));
        $this->assertEqualsWithDelta(65.00, $response->json('meta.pending_total'), 0.001);

        $this->assertFalse(collect($response->json('data'))->firstWhere('id', $vigente->id)['voided']);

        $papelera = collect($this->getJson('/api/packages?status=anulados')->json('data'));
        $this->assertTrue($papelera->firstWhere('id', $anulado->id)['voided']);
        $this->assertNotNull($admin);
    }

    public function test_el_almacen_ve_que_un_paquete_esta_anulado(): void
    {
        $this->signIn('admin');
        $package = $this->package();

        $this->postJson("/api/staff/finances/packages/{$package->id}/void", [
            'reason' => 'Se devolvió',
        ])->assertOk();

        // La lista normal ya no lo trae: vive en la papelera.
        $this->assertNull(
            collect($this->getJson('/api/staff/packages')->json('data'))
                ->firstWhere('id', $package->id),
        );

        $fila = collect($this->getJson('/api/staff/packages?status=anulados')->json('data'))
            ->firstWhere('id', $package->id);

        $this->assertTrue($fila['voided']);
        $this->assertSame('Se devolvió', $fila['void_reason']);
    }

    public function test_se_anota_a_mano_el_numero_de_solicitud(): void
    {
        $this->signIn('admin');
        $package = $this->package();

        $this->patchJson("/api/staff/finances/packages/{$package->id}", [
            'request_number' => 'SH173530',
        ])->assertJsonPath('data.request_number', 'SH173530');

        // En blanco lo borra, no guarda una cadena vacía.
        $this->patchJson("/api/staff/finances/packages/{$package->id}", [
            'request_number' => '',
        ])->assertJsonPath('data.request_number', null);
    }

    public function test_el_resumen_por_mes_no_cuenta_ni_suma_los_anulados(): void
    {
        $this->signIn('admin');

        $this->package(['received_at' => now()->setMonth(9)->setDay(10)]);
        $anulado = $this->package(['received_at' => now()->setMonth(9)->setDay(11)]);
        $sinCosto = $this->package([
            'received_at' => now()->setMonth(9)->setDay(12),
            'cost' => null,
        ]);

        $this->postJson("/api/staff/finances/packages/{$anulado->id}/void")->assertOk();

        $mes = collect($this->getJson('/api/staff/finances')->json('data.months'))
            ->firstWhere('month', 9);

        // Dos paquetes del mes: el costeado y el que falta costear. El
        // anulado no cuenta.
        $this->assertSame(2, $mes['packages']);
        $this->assertEqualsWithDelta(34.90, $mes['cost'], 0.001);
        $this->assertEqualsWithDelta(65.00, $mes['revenue'], 0.001);
        $this->assertEqualsWithDelta(30.10, $mes['profit'], 0.001);

        // Lo anulado no aparece por ningún lado del resumen.
        $this->assertArrayNotHasKey('voided', $mes);
        $this->assertArrayNotHasKey('pending', $mes);
        $this->assertNotNull($sinCosto);
    }

    public function test_propone_el_costo_segun_la_tarifa_pero_no_lo_guarda(): void
    {
        $this->signIn('admin');
        $this->package(['weight_lb' => 1.05, 'cost' => null]);

        $fila = $this->getJson('/api/staff/finances')->json('data.rows.0');

        // 1.05 lb × la tarifa configurada.
        $this->assertEqualsWithDelta(
            round(1.05 * config('tikabox.cost_per_pound'), 2),
            $fila['suggested_cost'],
            0.001,
        );

        // La propuesta no se guarda: el paquete sigue sin costo hasta que
        // alguien lo confirme.
        $this->assertNull($fila['cost']);
        $this->assertNull($fila['profit']);
        $this->assertSame(1, $this->getJson('/api/staff/finances')->json('data.pending'));
    }

    public function test_un_paquete_anulado_no_sale_entre_los_activos(): void
    {
        $this->signIn('admin');

        $vigente = $this->package();
        $anulado = $this->package();

        $this->postJson("/api/staff/finances/packages/{$anulado->id}/void")->assertOk();

        $activos = collect($this->getJson('/api/staff/packages?status=activos')->json('data'))
            ->pluck('id');

        $this->assertSame([$vigente->id], $activos->all());

        // Tampoco entre todos: la papelera es un lugar aparte.
        $todos = collect($this->getJson('/api/staff/packages')->json('data'))->pluck('id');
        $this->assertSame([$vigente->id], $todos->all());

        // Y en la papelera está solo el anulado.
        $papelera = $this->getJson('/api/staff/packages?status=anulados');
        $this->assertSame(
            [$anulado->id],
            collect($papelera->json('data'))->pluck('id')->all(),
        );
        $this->assertSame(1, $papelera->json('meta.voided_total'));
    }

    public function test_el_contador_de_anulados_respeta_la_busqueda(): void
    {
        $this->signIn('admin');

        $diego = User::factory()->create(['role' => 'cliente', 'name' => 'Diego Rodríguez']);
        $otro = User::factory()->create(['role' => 'cliente', 'name' => 'Ana Mora']);

        $suyo = $this->package(['user_id' => $diego->id]);
        $ajeno = $this->package(['user_id' => $otro->id]);

        $this->postJson("/api/staff/finances/packages/{$suyo->id}/void")->assertOk();
        $this->postJson("/api/staff/finances/packages/{$ajeno->id}/void")->assertOk();

        // Sin filtro: los dos.
        $this->assertSame(
            2,
            $this->getJson('/api/staff/packages')->json('meta.voided_total'),
        );

        // Buscando a Diego, el contador tiene que hablar de lo mismo que la
        // lista: si no, el chip dice 12 mientras se ve un solo paquete.
        $this->assertSame(
            1,
            $this->getJson('/api/staff/packages?search=Diego')->json('meta.voided_total'),
        );

        $this->assertSame(
            1,
            $this->getJson("/api/staff/packages?customer={$diego->id}")
                ->json('meta.voided_total'),
        );
    }

    public function test_el_cliente_ve_sus_anulados_en_una_papelera_aparte(): void
    {
        $admin = $this->signIn('admin');
        $customer = User::factory()->create(['role' => 'cliente']);

        $vigente = $this->package(['user_id' => $customer->id]);
        $anulado = $this->package(['user_id' => $customer->id]);

        $this->postJson("/api/staff/finances/packages/{$anulado->id}/void")->assertOk();

        $this->actingAs($customer);
        $customer->withAccessToken($customer->createToken('app', ['*'])->accessToken);

        // La lista normal no lo trae, pero sí dice cuántos hay guardados.
        $normal = $this->getJson('/api/packages');
        $this->assertSame(
            [$vigente->id],
            collect($normal->json('data'))->pluck('id')->all(),
        );
        $this->assertSame(1, $normal->json('meta.voided_total'));

        // Y la papelera trae solo el anulado.
        $this->assertSame(
            [$anulado->id],
            collect($this->getJson('/api/packages?status=anulados')->json('data'))
                ->pluck('id')->all(),
        );

        $this->assertNotNull($admin);
    }

    public function test_el_cliente_filtra_lo_que_sigue_en_camino(): void
    {
        $customer = User::factory()->create(['role' => 'cliente']);

        $enRuta = $this->package(['user_id' => $customer->id, 'status' => 'en_ruta']);
        $this->package(['user_id' => $customer->id, 'status' => 'entregado']);

        $this->actingAs($customer);
        $customer->withAccessToken($customer->createToken('app', ['*'])->accessToken);

        $this->assertSame(
            [$enRuta->id],
            collect($this->getJson('/api/packages?status=activos')->json('data'))
                ->pluck('id')->all(),
        );
    }

    /**
     * Un solo buscador para todo.
     *
     * Quien busca tiene un dato en la mano —un rastreo, un correo, un
     * nombre— y no sabe en qué columna vive.
     */
    public function test_el_buscador_encuentra_por_rastreo_y_por_cliente(): void
    {
        $this->signIn('admin');

        $cliente = User::factory()->create([
            'role' => 'cliente',
            'name' => 'Vivian Rodríguez',
            'email' => 'vivian@ejemplo.test',
        ]);

        $this->package(['tracking_number' => 'TBA111', 'user_id' => $cliente->id]);
        $this->package(['tracking_number' => 'TBA999']);

        $porRastreo = $this->getJson('/api/staff/finances?search=TBA111')->json('data.rows');
        $this->assertCount(1, $porRastreo);
        $this->assertSame('TBA111', $porRastreo[0]['tracking_number']);

        $porCorreo = $this->getJson('/api/staff/finances?search=vivian@')->json('data.rows');
        $this->assertCount(1, $porCorreo);

        $porNombre = $this->getJson('/api/staff/finances?search=Vivian')->json('data.rows');
        $this->assertCount(1, $porNombre);
    }

    /** Lo que se suma es lo que se está viendo, no todo el periodo. */
    public function test_los_totales_siguen_al_buscador(): void
    {
        $this->signIn('admin');

        $this->package(['tracking_number' => 'TBA111', 'total' => 65, 'cost' => 34.90]);
        $this->package(['tracking_number' => 'TBA999', 'total' => 13, 'cost' => 6.98]);

        $totals = $this->getJson('/api/staff/finances?search=TBA111')->json('data.totals');

        $this->assertSame(1, $totals['packages']);
        $this->assertEqualsWithDelta(65.0, $totals['revenue'], 0.001);
    }
}
