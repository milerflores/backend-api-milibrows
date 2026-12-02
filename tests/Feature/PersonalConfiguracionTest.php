<?php

namespace Tests\Feature;

use App\Models\CanalNotificacion;
use App\Models\Cita;
use App\Models\Empleado;
use App\Models\NivelFidelizacion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\Soporte;
use Tests\TestCase;

class PersonalConfiguracionTest extends TestCase
{
    use RefreshDatabase, Soporte;

    private function admin(): User
    {
        $u = $this->usuario('administracion');
        $this->activarMfaConfirmado($u);
        $this->actingAs($u)->withSession(['mfa_usuario' => $u->id]);

        return $u;
    }

    public function test_admin_gestiona_personal_horarios_ausencias_y_recepcion_no_puede(): void
    {
        $this->admin();
        $dniId = $this->idTipoDni();
        $d = [
            'id_tipo_documento' => $dniId,
            'numero_documento' => '45678912',
            'nombre' => 'Estilista',
            'apellido_paterno' => 'Prueba',
            'correo' => 'personal@example.test',
            'rol' => 'estilista',
            'contrasena' => 'InicialSegura123',
            'admite_reservas' => true,
        ];
        $id = $this->postJson('/api/v1/empleados', $d)->assertCreated()->json('datos.id');
        $this->getJson('/api/v1/empleados/'.$id)->assertOk()->assertJsonPath('datos.cuenta.correo', $d['correo']);
        $this->putJson('/api/v1/empleados/'.$id.'/horarios', ['horarios' => [['dia_semana' => 1, 'hora_inicio' => '10:00', 'hora_fin' => '14:00']]])->assertOk();
        $this->putJson('/api/v1/empleados/'.$id.'/horarios', ['horarios' => [['dia_semana' => 1, 'hora_inicio' => '14:00', 'hora_fin' => '10:00']]])->assertUnprocessable();

        // Ausencias del empleado.
        $ausenciaId = $this->postJson('/api/v1/empleados/'.$id.'/ausencias', [
            'fecha_inicio' => now()->addDays(5)->setTime(10, 0)->toIso8601String(),
            'fecha_fin' => now()->addDays(5)->setTime(14, 0)->toIso8601String(),
            'motivo' => 'Capacitación',
        ])->assertCreated()->json('datos.id');
        $this->getJson('/api/v1/empleados/'.$id.'/ausencias')->assertOk()->assertJsonCount(1, 'datos');
        $this->deleteJson('/api/v1/empleados/'.$id.'/ausencias/'.$ausenciaId)->assertNoContent();

        $this->patchJson('/api/v1/empleados/'.$id.'/cuenta', ['correo' => 'nuevo@example.test', 'activo' => false])->assertOk();
        $this->putJson('/api/v1/empleados/'.$id.'/cuenta/contrasena', ['contrasena' => 'CambioSeguro123'])->assertNoContent();
        $u = Empleado::find($id)->usuario;
        $this->assertTrue(Hash::check('CambioSeguro123', $u->contrasena));

        $recepcion = $this->usuario('recepcion');
        $this->actingAs($recepcion)->postJson('/api/v1/empleados', $d)->assertForbidden();
        $this->getJson('/api/v1/administracion/resumen')->assertForbidden();
        $this->postJson('/api/v1/clientes', [
            'id_tipo_documento' => $dniId,
            'numero_documento' => '87654321',
            'nombre' => 'Sin',
            'apellido_paterno' => 'Cuenta',
        ])->assertCreated();
    }

    public function test_configuracion_cierres_no_invalidan_citas_y_niveles_crud_dinamico(): void
    {
        [$u, $e, $ss, $d] = $this->escenario();
        $id = $this->actingAs($u)->postJson('/api/v1/citas', $d)->assertCreated()->json('datos.id');
        $this->admin();

        $this->putJson('/api/v1/configuracion/horario-estudio', ['horario' => []])->assertConflict();
        $this->putJson('/api/v1/empleados/'.$e->empleado->id.'/servicios', ['ids_servicios' => []])->assertConflict();
        $this->putJson('/api/v1/empleados/'.$e->empleado->id.'/horarios', ['horarios' => []])->assertConflict();

        // Cierre del estudio que choca con la cita confirmada falla (409); en otra fecha pasa (201).
        $this->postJson('/api/v1/configuracion/cierres-estudio', [
            'fecha' => $d['fecha'],
            'motivo' => 'Feriado',
        ])->assertConflict();
        $cierreId = $this->postJson('/api/v1/configuracion/cierres-estudio', [
            'fecha' => now()->addDays(20)->format('Y-m-d'),
            'motivo' => 'Feriado futuro',
        ])->assertCreated()->json('datos.id');
        $this->getJson('/api/v1/configuracion/cierres-estudio')->assertOk()->assertJsonCount(1, 'datos');
        $this->deleteJson('/api/v1/configuracion/cierres-estudio/'.$cierreId)->assertNoContent();

        $this->patchJson('/api/v1/administracion/servicios/'.$ss[0]->id, ['precio' => 50])->assertOk();
        $this->assertSame('28.50', Cita::find($id)->servicios->first()->precio_final);

        // CRUD dinámico de niveles de fidelización + tasa en configuración del estudio.
        $this->putJson('/api/v1/configuracion/estudio', ['monto_por_punto' => '2.00'])
            ->assertOk()
            ->assertJsonPath('datos.monto_por_punto', '2.00');

        $glow = NivelFidelizacion::where('puntos_minimos', 0)->sole();
        $this->deleteJson('/api/v1/fidelizacion/niveles/'.$glow->id)->assertConflict();
        $this->patchJson('/api/v1/fidelizacion/niveles/'.$glow->id, ['activo' => false])->assertUnprocessable();

        $platinoId = $this->postJson('/api/v1/fidelizacion/niveles', [
            'nombre' => 'Platino',
            'puntos_minimos' => 120,
            'porcentaje_descuento' => '20.00',
            'activo' => true,
        ])->assertCreated()->json('datos.id');

        $this->postJson('/api/v1/fidelizacion/puntos/ajustes', [
            'id_cliente' => $u->idCliente(),
            'puntos' => 120,
            'motivo' => 'Bono de bienvenida',
        ])->assertCreated();
        $this->getJson('/api/v1/clientes/'.$u->idCliente().'/fidelizacion')
            ->assertOk()
            ->assertJsonPath('datos.puntos', 120)
            ->assertJsonPath('datos.nivel.nombre', 'Platino');

        $this->deleteJson('/api/v1/fidelizacion/niveles/'.$platinoId)->assertNoContent();

        $canalCorreo = CanalNotificacion::where('codigo', 'correo')->sole();
        $this->putJson('/api/v1/configuracion/notificaciones', [
            'anticipacion_recordatorio_min' => 60,
            'canales' => [['id' => $canalCorreo->id, 'activo' => true]],
        ])->assertOk()->assertJsonPath('datos.anticipacion_recordatorio_min', 60);

        $this->getJson('/api/v1/administracion/resumen')->assertOk();
    }
}
