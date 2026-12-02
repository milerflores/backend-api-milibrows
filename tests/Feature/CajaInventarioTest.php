<?php

namespace Tests\Feature;

use App\Models\Cita;
use App\Models\Insumo;
use App\Models\MetodoPago;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Soporte;
use Tests\TestCase;

class CajaInventarioTest extends TestCase
{
    use RefreshDatabase, Soporte;

    public function test_pagos_parciales_puntos_anulacion_en_tabla_propia_y_metodos_yape_plin(): void
    {
        [$u, $e, $ss, $d] = $this->escenario();
        $id = $this->actingAs($u)->postJson('/api/v1/citas', $d)->assertCreated()->json('datos.id');
        $recepcion = $this->usuario('recepcion');

        $metodos = $this->actingAs($recepcion)->getJson('/api/v1/caja/metodos-pago')->assertOk()->json('datos');
        $codigos = array_column($metodos, 'codigo');
        $this->assertContains('yape', $codigos);
        $this->assertContains('plin', $codigos);

        $yapeId = MetodoPago::where('codigo', 'yape')->value('id');
        $efectivoId = MetodoPago::where('codigo', 'efectivo')->value('id');

        // No se puede cobrar antes de completar.
        $this->postJson('/api/v1/caja/cobros', ['id_cita' => $id, 'id_metodo_pago' => $yapeId, 'importe' => '20.00'])->assertConflict();

        $c = Cita::with('servicios')->find($id);
        $this->travelTo($c->fechaHoraFin()->addMinute());
        // 2 servicios realizados a 28.50 cada uno = 57.00 total.
        $resultados = $c->servicios->map(fn ($s, $i) => [
            'id_servicio_cita' => $s->id,
            'estado_servicio' => $i < 2 ? 'realizado' : 'no_realizado',
            'motivo_estado_servicio' => $i < 2 ? null : 'Prueba',
        ])->all();
        $this->actingAs($e)->postJson('/api/v1/citas/'.$id.'/completar', ['servicios' => $resultados])->assertOk();

        // Pago parcial 1: 30.50 -> 30 puntos (floor(30.50/1) - 0).
        $cobro1 = $this->actingAs($recepcion)->postJson('/api/v1/caja/cobros', [
            'id_cita' => $id,
            'id_metodo_pago' => $yapeId,
            'importe' => '30.50',
            'referencia_pago' => 'YAPE-001',
        ])->assertCreated()->assertJsonPath('puntos_otorgados', 30)->json('datos.id');

        // Pago parcial 2: 26.50 -> acumulado 57.00 -> 27 puntos (57 - 30).
        $this->postJson('/api/v1/caja/cobros', [
            'id_cita' => $id,
            'id_metodo_pago' => $efectivoId,
            'importe' => '26.50',
        ])->assertCreated()->assertJsonPath('puntos_otorgados', 27);

        // Exceder el saldo devuelve 422.
        $this->postJson('/api/v1/caja/cobros', [
            'id_cita' => $id,
            'id_metodo_pago' => $efectivoId,
            'importe' => '1.00',
        ])->assertUnprocessable();

        // Cliente ve sus pagos y 57 puntos.
        $this->actingAs($u)->getJson('/api/v1/mi-perfil/pagos')->assertOk()->assertJsonCount(2, 'datos');
        $this->getJson('/api/v1/mi-perfil/fidelizacion')->assertOk()->assertJsonPath('datos.puntos', 57);

        // Anular cobro 1 (30.50): registra en anulaciones_cobro, queda 26.50 -> esperado 26 puntos (reversion -30 + ajuste -1).
        $this->actingAs($recepcion)->postJson('/api/v1/caja/cobros/'.$cobro1.'/anular', ['motivo' => 'Error de monto'])
            ->assertOk()
            ->assertJsonPath('datos.anulado', true)
            ->assertJsonPath('datos.anulacion.motivo', 'Error de monto');
        $this->assertDatabaseHas('anulaciones_cobro', ['id_cobro' => $cobro1, 'id_usuario' => $recepcion->id]);
        $this->actingAs($u)->getJson('/api/v1/mi-perfil/fidelizacion')->assertOk()->assertJsonPath('datos.puntos', 26);
    }

    public function test_stock_entero_entregas_agrupadas_agotar_devolver_y_perdido(): void
    {
        $admin = $this->usuario('administracion');
        $this->activarMfaConfirmado($admin);
        $e = $this->usuario('estilista');
        $this->actingAs($admin)->withSession(['mfa_usuario' => $admin->id]);

        $idGuantes = $this->postJson('/api/v1/inventario/insumos', [
            'nombre' => 'Guantes',
            'id_categoria' => 1,
            'existencias_minimas' => 2,
        ])->assertCreated()->json('datos.id');

        $idPigmento = $this->postJson('/api/v1/inventario/insumos', [
            'nombre' => 'Pigmento',
            'id_categoria' => 1,
            'existencias_minimas' => 1,
        ])->assertCreated()->json('datos.id');

        $this->postJson('/api/v1/inventario/movimientos', [
            'id_insumo' => $idGuantes,
            'tipo_movimiento' => 'entrada',
            'variacion_cantidad' => 10,
            'motivo' => 'Inicial',
        ])->assertCreated();
        $this->postJson('/api/v1/inventario/movimientos', [
            'id_insumo' => $idPigmento,
            'tipo_movimiento' => 'entrada',
            'variacion_cantidad' => 5,
            'motivo' => 'Inicial',
        ])->assertCreated();

        // Entrega agrupada de dos insumos en una sola operación.
        $entrega = $this->postJson('/api/v1/inventario/entregas', [
            'id_empleado' => $e->empleado->id,
            'observacion' => 'Kit inicial',
            'items' => [
                ['id_insumo' => $idGuantes, 'cantidad' => 3],
                ['id_insumo' => $idPigmento, 'cantidad' => 2],
            ],
        ])->assertCreated()->json('datos');
        $this->assertCount(2, $entrega['asignaciones']);
        $idMovGuantes = $entrega['asignaciones'][0]['id_movimiento'];
        $idMovPigmento = $entrega['asignaciones'][1]['id_movimiento'];

        // Exceder stock falla atómicamente (409).
        $this->postJson('/api/v1/inventario/entregas', [
            'id_empleado' => $e->empleado->id,
            'items' => [['id_insumo' => $idGuantes, 'cantidad' => 8]],
        ])->assertConflict();

        $this->assertSame(7, Insumo::find($idGuantes)->existencias_actuales);
        $this->assertSame(3, Insumo::find($idPigmento)->existencias_actuales);
        $this->assertDatabaseCount('entregas_insumos', 1);
        $this->assertDatabaseCount('asignaciones_insumos', 2);

        // Estilista ajena no puede agotar; titular sí.
        $ajena = $this->usuario('estilista');
        $this->actingAs($ajena)->postJson('/api/v1/inventario/asignaciones/'.$idMovGuantes.'/agotar')->assertForbidden();
        $this->actingAs($e)->postJson('/api/v1/inventario/asignaciones/'.$idMovGuantes.'/agotar')
            ->assertOk()
            ->assertJsonPath('datos.estado', 'agotado');
        $this->getJson('/api/v1/inventario/asignaciones')->assertOk()
            ->assertJsonPath('datos.0.empleado.id', $e->empleado->id)
            ->assertJsonMissingPath('datos.0.empleado.usuario');

        // Administración devuelve el pigmento asignado -> repone stock y enlaza id_movimiento_devolucion.
        $this->actingAs($admin)->withSession(['mfa_usuario' => $admin->id]);
        $dev = $this->postJson('/api/v1/inventario/asignaciones/'.$idMovPigmento.'/devolver', ['motivo' => 'Sin abrir'])
            ->assertOk()
            ->assertJsonPath('datos.estado', 'devuelto')
            ->json('datos');
        $this->assertNotNull($dev['id_movimiento_devolucion']);
        $this->assertSame(5, Insumo::find($idPigmento)->existencias_actuales);

        // Nueva entrega para probar estado perdido.
        $entrega2 = $this->postJson('/api/v1/inventario/entregas', [
            'id_empleado' => $e->empleado->id,
            'items' => [['id_insumo' => $idGuantes, 'cantidad' => 1]],
        ])->assertCreated()->json('datos');
        $idMovPerdido = $entrega2['asignaciones'][0]['id_movimiento'];
        $this->postJson('/api/v1/inventario/asignaciones/'.$idMovPerdido.'/marcar-perdido')
            ->assertOk()
            ->assertJsonPath('datos.estado', 'perdido');
        $this->assertSame(6, Insumo::find($idGuantes)->existencias_actuales);
    }
}
