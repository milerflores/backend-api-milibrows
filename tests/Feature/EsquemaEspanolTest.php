<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\Soporte;
use Tests\TestCase;

class EsquemaEspanolTest extends TestCase
{
    use RefreshDatabase, Soporte;

    public function test_esquema_normalizado_y_json_del_negocio_usan_espanol_sin_exponer_secretos(): void
    {
        foreach (['usuarios', 'personas', 'empleados', 'servicios', 'citas', 'insumos', 'notas_servicio'] as $tabla) {
            $this->assertTrue(Schema::hasColumns($tabla, ['fecha_creacion', 'fecha_actualizacion']));
            $this->assertFalse(Schema::hasColumn($tabla, 'created_at'));
            $this->assertFalse(Schema::hasColumn($tabla, 'updated_at'));
        }
        $this->assertTrue(Schema::hasColumn('clientes', 'fecha_creacion'));
        $this->assertFalse(Schema::hasColumn('clientes', 'fecha_actualizacion'));

        foreach ([
            'tipos_documento',
            'autenticacion_dos_factores',
            'codigos_respaldo',
            'canales_notificacion',
            'horarios_empleados',
            'cierres_estudio',
            'ausencias_empleados',
            'descuentos_manuales_servicio',
            'notas_servicio',
            'anulaciones_cobro',
            'entregas_insumos',
            'historial_cita',
            'movimientos_puntos',
            'motivos_descuento',
            'categorias_servicio',
        ] as $tablaNueva) {
            $this->assertTrue(Schema::hasTable($tablaNueva), "Falta la tabla {$tablaNueva}");
        }

        foreach ([
            'jornadas_empleados',
            'notas_cita',
            'descuentos_manuales_cita',
            'cajas',
            'turnos_caja',
            'unidades_medida',
            'categorias_servicios',
            'especialidades',
            'programas_sellos',
            'intentos_notificacion',
        ] as $eliminada) {
            $this->assertFalse(Schema::hasTable($eliminada), "Tabla obsoleta presente: {$eliminada}");
        }

        $usuario = User::factory()->create();
        $this->activarMfaConfirmado($usuario);
        $json = $usuario->fresh('autenticacionDosFactores')->toArray();
        $this->assertArrayHasKey('correo', $json);
        $this->assertArrayHasKey('fecha_creacion', $json);
        $this->assertArrayNotHasKey('contrasena', $json);
        $this->assertArrayNotHasKey('secreto', $json['autenticacion_dos_factores']);

        $usuario->forceFill(['fecha_verificacion_correo' => null])->save();
        $this->assertFalse($usuario->hasVerifiedEmail());
        $this->assertTrue($usuario->markEmailAsVerified());
        $this->assertTrue($usuario->fresh()->hasVerifiedEmail());
        $this->assertSame($usuario->correo, $usuario->getEmailForVerification());
        $this->assertTrue(Schema::hasColumns('sessions', ['user_id', 'last_activity']));
        $this->assertTrue(Schema::hasColumns('personal_access_tokens', ['tokenable_id', 'abilities', 'expires_at']));
    }
}
