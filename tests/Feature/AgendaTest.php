<?php

namespace Tests\Feature;

use App\Models\AusenciaEmpleado;
use App\Models\CierreEstudio;
use App\Models\Cita;
use App\Models\HorarioEmpleado;
use App\Models\MotivoDescuento;
use App\Models\Servicio;
use App\Modules\Agenda\AgendaService;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Soporte;
use Tests\TestCase;

class AgendaTest extends TestCase
{
    use RefreshDatabase, Soporte;

    public function test_reserva_multi_especialista_y_descuento_automatico_glow(): void
    {
        [$cliente, $estilista1, $servicios, $datos] = $this->escenario();
        $estilista2 = $this->usuario('estilista');
        foreach (range(1, 6) as $dia) {
            HorarioEmpleado::create(['id_empleado' => $estilista2->empleado->id, 'dia_semana' => $dia, 'hora_inicio' => '10:00', 'hora_fin' => '22:00']);
        }
        $estilista2->empleado->servicios()->attach($servicios->pluck('id')->all());

        $payload = [
            'fecha' => $datos['fecha'],
            'servicios' => [
                ['id_servicio' => $servicios[0]->id, 'id_empleado' => $estilista1->empleado->id, 'hora_inicio' => '12:00'],
                ['id_servicio' => $servicios[1]->id, 'id_empleado' => $estilista2->empleado->id, 'hora_inicio' => '12:00'],
            ],
        ];
        $res = $this->actingAs($cliente)->postJson('/api/v1/citas', $payload)->assertCreated();
        // Nivel Glow (5%) sobre S/ 30.00 -> descuento 1.50, precio final 28.50.
        $res->assertJsonPath('datos.origen', 'web')
            ->assertJsonPath('datos.nivel.nombre', 'Glow')
            ->assertJsonPath('datos.servicios.0.precio_lista', '30.00')
            ->assertJsonPath('datos.servicios.0.monto_descuento_automatico', '1.50')
            ->assertJsonPath('datos.servicios.0.precio_final', '28.50');
        $this->actingAs($estilista1)->getJson('/api/v1/citas')->assertOk()->assertJsonCount(1, 'datos');
        $this->actingAs($estilista2)->getJson('/api/v1/citas')->assertOk()->assertJsonCount(1, 'datos');
    }

    public function test_limite_de_servicios_por_cita_aplica_a_reservas_nuevas_y_se_publica(): void
    {
        [$cliente, $estilista, $servicios, $datos] = $this->escenario();
        // Cita previa al límite (3 servicios) que debe seguir pudiendo reprogramarse.
        $previa = $this->actingAs($cliente)->postJson('/api/v1/citas', $datos)->assertCreated()->json('datos.id');
        config(['milibrows.max_servicios_cita' => 2]);

        $this->getJson('/api/v1/estudio')->assertOk()->assertJsonPath('datos.max_servicios_cita', 2);

        $ids = $servicios->map(fn ($s) => 'ids_servicios[]='.$s->id)->implode('&');
        $this->getJson('/api/v1/disponibilidad?fecha='.$datos['fecha'].'&'.$ids)
            ->assertUnprocessable()
            ->assertJsonPath('errores.ids_servicios.0', 'Una cita puede incluir como máximo 2 servicios.');

        $tres = ['fecha' => $datos['fecha'], 'servicios' => array_map(
            fn ($linea) => [...$linea, 'hora_inicio' => CarbonImmutable::createFromFormat('H:i', $linea['hora_inicio'])->addHours(3)->format('H:i')],
            $datos['servicios'],
        )];
        $this->postJson('/api/v1/citas', $tres)
            ->assertUnprocessable()
            ->assertJsonPath('errores.servicios.0', 'Una cita puede incluir como máximo 2 servicios.');

        $recepcion = $this->usuario('recepcion');
        $this->actingAs($recepcion)->postJson('/api/v1/citas', [...$tres, 'id_cliente' => $cliente->idCliente()])
            ->assertUnprocessable();

        $dos = [...$tres, 'servicios' => array_slice($tres['servicios'], 0, 2)];
        $this->actingAs($cliente)->postJson('/api/v1/citas', $dos)->assertCreated();

        $this->postJson('/api/v1/citas/'.$previa.'/reprogramar', ['fecha' => $datos['fecha']])->assertOk();
    }

    public function test_cliente_solo_cancela_o_reprograma_hasta_el_plazo_minimo_y_el_personal_siempre(): void
    {
        [$cliente, $estilista, $servicios, $datos] = $this->escenario();
        config(['milibrows.horas_minimas_cambio_cita' => 4]);
        $this->getJson('/api/v1/estudio')->assertOk()->assertJsonPath('datos.horas_minimas_cambio_cita', 4);

        $id = $this->actingAs($cliente)->postJson('/api/v1/citas', $datos)->assertCreated()->json('datos.id');
        $inicio = Cita::find($id)->fechaHoraInicio();

        // Con más de 4 horas de anticipación el cliente aún puede reprogramar.
        $this->travelTo($inicio->subHours(5));
        $this->postJson('/api/v1/citas/'.$id.'/reprogramar', ['fecha' => $datos['fecha']])->assertOk();

        // Dentro de las 4 horas previas ya no puede cancelar ni reprogramar.
        $this->travelTo($inicio->subHours(4)->addMinute());
        $mensaje = 'Solo puedes cancelar o reprogramar hasta 4 horas antes de tu cita. Comunícate con el estudio para cualquier cambio.';
        $this->postJson('/api/v1/citas/'.$id.'/cancelar')->assertConflict()->assertJsonPath('mensaje', $mensaje);
        $this->postJson('/api/v1/citas/'.$id.'/reprogramar', ['fecha' => $datos['fecha']])
            ->assertConflict()->assertJsonPath('mensaje', $mensaje);
        $this->assertSame('confirmada', Cita::find($id)->estado);

        // Recepción no tiene el límite.
        $this->actingAs($this->usuario('recepcion'))
            ->postJson('/api/v1/citas/'.$id.'/cancelar', ['motivo' => 'La clienta llamó al estudio'])
            ->assertOk()->assertJsonPath('datos.estado', 'cancelada');
    }

    public function test_cierres_estudio_y_ausencias_bloquean_disponibilidad_y_reservas(): void
    {
        [$cliente, $estilista, $servicios, $datos] = $this->escenario();
        $fecha = $datos['fecha'];

        // Cierre parcial de 12:00 a 13:00 impide reservar a las 12:00.
        $cierre = CierreEstudio::create([
            'fecha' => $fecha,
            'hora_inicio' => '12:00:00',
            'hora_fin' => '13:00:00',
            'motivo' => 'Mantenimiento',
        ]);
        $this->actingAs($cliente)->postJson('/api/v1/citas', $datos)->assertConflict();
        $cierre->delete();

        // Ausencia de la estilista de 11:30 a 14:00 impide reservar a las 12:00.
        AusenciaEmpleado::create([
            'id_empleado' => $estilista->empleado->id,
            'fecha_inicio' => $fecha.' 11:30:00',
            'fecha_fin' => $fecha.' 14:00:00',
            'motivo' => 'Permiso médico',
        ]);
        $this->actingAs($cliente)->postJson('/api/v1/citas', $datos)->assertConflict();
    }

    public function test_disponibilidad_reprogramacion_excluye_su_cita_y_conserva_precio(): void
    {
        [$u, $estilista, $servicios, $datos] = $this->escenario();
        $id = $this->actingAs($u)->postJson('/api/v1/citas', $datos)->assertCreated()->json('datos.id');
        $segunda = [
            'fecha' => $datos['fecha'],
            'servicios' => [
                ['id_servicio' => $servicios[0]->id, 'id_empleado' => $estilista->empleado->id, 'hora_inicio' => '13:30'],
                ['id_servicio' => $servicios[1]->id, 'id_empleado' => $estilista->empleado->id, 'hora_inicio' => '14:00'],
                ['id_servicio' => $servicios[2]->id, 'id_empleado' => $estilista->empleado->id, 'hora_inicio' => '14:30'],
            ],
        ];
        $this->postJson('/api/v1/citas', $segunda)->assertCreated();
        Servicio::whereIn('id', $servicios->pluck('id'))->update(['duracion_minutos' => 120, 'precio' => 99, 'activo' => false]);

        $resultado = $this->getJson('/api/v1/citas/'.$id.'/disponibilidad?fecha='.$datos['fecha'])
            ->assertOk()->assertJsonCount(1, 'datos')->assertJsonPath('datos.0.duracion_minutos', 90)->json('datos.0');
        $this->assertSame($estilista->empleado->id, $resultado['id_empleado']);
        $this->assertSame('10:00', $resultado['intervalos'][0]['hora_inicio']);
        $this->assertSame('13:30', $resultado['intervalos'][0]['hora_fin']);

        $c = Cita::with('servicios')->find($id);
        $choca = [
            'fecha' => $datos['fecha'],
            'servicios' => $c->servicios->map(fn ($s, $i) => [
                'id_servicio_cita' => $s->id,
                'hora_inicio' => CarbonImmutable::createFromFormat('H:i', '12:30')->addMinutes($i * 30)->format('H:i'),
            ])->all(),
        ];
        $this->postJson('/api/v1/citas/'.$id.'/reprogramar', $choca)->assertConflict();
        $this->postJson('/api/v1/citas/'.$id.'/reprogramar', ['fecha' => $datos['fecha']])
            ->assertOk()->assertJsonPath('datos.servicios.0.duracion_minutos', 30)->assertJsonPath('datos.servicios.0.precio_final', '28.50');
    }

    public function test_disponibilidad_reprogramacion_respeta_roles_propiedad_y_estado(): void
    {
        [$cliente, $estilista, $servicios, $datos] = $this->escenario();
        $id = $this->actingAs($cliente)->postJson('/api/v1/citas', $datos)->assertCreated()->json('datos.id');
        $url = '/api/v1/citas/'.$id.'/disponibilidad?fecha='.$datos['fecha'];
        $this->actingAs($this->usuario())->getJson($url)->assertForbidden();
        $this->actingAs($estilista)->getJson($url)->assertForbidden();
        $this->actingAs($this->usuario('recepcion'))->getJson($url)->assertOk();
        $admin = $this->usuario('administracion');
        $this->actingAs($admin)->getJson($url)->assertForbidden();
        $this->activarMfaConfirmado($admin);
        $this->withSession(['mfa_usuario' => $admin->id])->getJson($url)->assertOk();
        $this->actingAs($cliente)->getJson('/api/v1/citas/'.$id.'/disponibilidad?fecha=2000-01-01')->assertUnprocessable();
        $this->travelTo(Cita::find($id)->fechaHoraInicio()->addMinute());
        $this->getJson($url)->assertConflict();
        $this->actingAs($this->usuario('recepcion'))->postJson('/api/v1/citas/'.$id.'/cancelar', ['motivo' => 'Cambio de plan'])->assertOk();
        $this->getJson($url)->assertConflict();
    }

    public function test_tramos_contiguos_se_unen_y_una_pausa_real_impide_reservar(): void
    {
        [$u, $estilista, $ss, $d] = $this->escenario();
        $e = $estilista->empleado;
        $e->horarios()->where('dia_semana', 1)->delete();
        foreach ([['10:00', '12:00'], ['12:00', '16:00']] as [$desde, $hasta]) {
            $e->horarios()->create(['dia_semana' => 1, 'hora_inicio' => $desde, 'hora_fin' => $hasta]);
        }
        $d['servicios'] = [
            ['id_servicio' => $ss[0]->id, 'id_empleado' => $e->id, 'hora_inicio' => '11:30'],
            ['id_servicio' => $ss[1]->id, 'id_empleado' => $e->id, 'hora_inicio' => '12:00'],
            ['id_servicio' => $ss[2]->id, 'id_empleado' => $e->id, 'hora_inicio' => '12:30'],
        ];
        $id = $this->actingAs($u)->postJson('/api/v1/citas', $d)->assertCreated()->json('datos.id');
        // Cliente cancela sin motivo -> guarda texto por defecto en historial_cita.
        $this->postJson('/api/v1/citas/'.$id.'/cancelar')->assertOk();
        $this->assertDatabaseHas('historial_cita', [
            'id_cita' => $id,
            'tipo_cambio' => 'cancelacion',
            'motivo' => 'Cancelada por el cliente',
        ]);
        $e->horarios()->where('dia_semana', 1)->where('hora_inicio', '12:00')->update(['hora_inicio' => '12:15']);
        $this->postJson('/api/v1/citas', $d)->assertConflict();
    }

    public function test_autorizacion_se_revalida_dentro_de_la_transaccion(): void
    {
        [$u, $estilista, $ss, $d] = $this->escenario();
        $id = $this->actingAs($u)->postJson('/api/v1/citas', $d)->assertCreated()->json('datos.id');
        $otro = $this->usuario('estilista');
        $otro->empleado->servicios()->attach($ss->pluck('id')->all());
        $c = Cita::with('servicios')->find($id);
        $this->assertTrue($estilista->can('update', $c));
        $c->servicios()->update(['id_empleado' => $otro->empleado->id]);
        $this->expectException(AuthorizationException::class);
        app(AgendaService::class)->cambiar($estilista, $id, 'cancelar', ['motivo' => 'Prueba']);
    }

    public function test_atencion_parcial_notas_por_servicio_descuento_manual_y_historial(): void
    {
        [$u, $e, $ss, $d] = $this->escenario();
        $id = $this->actingAs($u)->postJson('/api/v1/citas', $d)->assertCreated()->json('datos.id');
        $c = Cita::with('servicios')->find($id);
        $recepcion = $this->usuario('recepcion');
        $motivo = MotivoDescuento::create(['nombre' => 'Cortesía', 'activo' => true]);

        // Descuento manual de S/ 0 no permitido (CHECK > 0).
        $sc0 = $c->servicios->first();
        $this->actingAs($recepcion)
            ->putJson("/api/v1/citas/{$id}/servicios/{$sc0->id}/descuento-manual", ['monto' => '0.00', 'id_motivo_descuento' => $motivo->id])
            ->assertUnprocessable();

        // Descuento manual de S/ 3.50 sobre el primer servicio (28.50 -> 25.00).
        $this->actingAs($recepcion)
            ->putJson("/api/v1/citas/{$id}/servicios/{$sc0->id}/descuento-manual", ['monto' => '3.50', 'id_motivo_descuento' => $motivo->id])
            ->assertOk()
            ->assertJsonPath('datos.servicios.0.precio_final', '25.00');

        $this->travelTo($c->fechaHoraFin()->addMinute());
        $resultados = $c->servicios->map(fn ($s, $i) => [
            'id_servicio_cita' => $s->id,
            'estado_servicio' => $i < 2 ? 'realizado' : 'no_realizado',
            'motivo_estado_servicio' => $i < 2 ? null : 'Cliente decidió omitirlo',
            'nota' => $i === 0 ? ['descripcion_tratamiento' => 'Laminado suave', 'observaciones' => 'Sin irritación'] : null,
        ])->all();
        $this->actingAs($e)->postJson('/api/v1/citas/'.$id.'/completar', ['servicios' => $resultados])
            ->assertOk()
            ->assertJsonPath('datos.servicios.0.nota.descripcion_tratamiento', 'Laminado suave');
        $this->postJson('/api/v1/citas/'.$id.'/completar', ['servicios' => $resultados])->assertConflict();

        // Actualizar nota individual en el segundo servicio.
        $sc1 = $c->servicios[1];
        $this->putJson("/api/v1/citas/{$id}/servicios/{$sc1->id}/nota", [
            'descripcion_tratamiento' => 'Tinte castaño',
            'observaciones' => 'Buena fijación',
        ])->assertOk()->assertJsonPath('datos.servicios.1.nota.descripcion_tratamiento', 'Tinte castaño');

        $this->assertDatabaseCount('cobros', 0);
        // Sin cobro todavía: 0 puntos, nivel Glow, 1 visita, 2 servicios realizados.
        $this->actingAs($u)->getJson('/api/v1/mi-perfil/fidelizacion')
            ->assertOk()
            ->assertJsonPath('datos.puntos', 0)
            ->assertJsonPath('datos.visitas', 1)
            ->assertJsonPath('datos.servicios_realizados', 2)
            ->assertJsonPath('datos.nivel.nombre', 'Glow');
        $this->getJson('/api/v1/mi-perfil/historial')->assertOk()->assertJsonCount(2, 'datos');
    }

    public function test_token_movil_permite_reservar_y_gestionar_sus_citas_y_contacto(): void
    {
        [$u, $e, $ss, $d] = $this->escenario();
        $token = $u->createToken('Android', ['cliente:movil'])->plainTextToken;
        $this->app['auth']->forgetGuards();
        $this->withHeader('Origin', 'https://movil.invalid');
        $this->withToken($token)->postJson('/api/v1/citas', $d)->assertCreated();
        $c = Cita::with('servicios')->first();
        $reprog = [
            'fecha' => $c->fecha->addDay()->format('Y-m-d'),
        ];
        $this->postJson('/api/v1/citas/'.$c->id.'/reprogramar', $reprog)
            ->assertOk()->assertJsonPath('datos.servicios.0.precio_final', '28.50');
        $this->patchJson('/api/v1/mi-perfil', ['nombre' => 'Ana', 'apellido_paterno' => 'Móvil', 'telefono' => '987654321'])
            ->assertOk()->assertJsonPath('datos.persona.telefono', '987654321');
        $this->postJson('/api/v1/citas/'.$c->id.'/completar', [])->assertForbidden();
        $this->postJson('/api/v1/citas/'.$c->id.'/marcar-inasistencia', [])->assertForbidden();
        $this->getJson('/api/v1/administracion/servicios')->assertForbidden();
        $this->postJson('/api/v1/citas/'.$c->id.'/cancelar', ['motivo' => 'Cambio de planes'])
            ->assertOk()->assertJsonPath('datos.estado', 'cancelada');
        $this->postJson('/api/v1/citas/'.$c->id.'/reprogramar', $reprog)->assertConflict();
    }
}
