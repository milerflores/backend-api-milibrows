<?php

namespace Tests\Feature;

use App\Models\Aviso;
use App\Models\CanalNotificacion;
use App\Models\Cita;
use App\Modules\Avisos\AvisosService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Soporte;
use Tests\TestCase;

class AvisosTest extends TestCase
{
    use RefreshDatabase, Soporte;

    public function test_avisos_por_canal_activo_y_recordatorios_obsoletos_se_descartan(): void
    {
        [$u, $e, $ss, $d] = $this->escenario();
        CanalNotificacion::where('codigo', 'correo')->update(['activo' => true]);

        $id = $this->actingAs($u)->postJson('/api/v1/citas', $d)->assertCreated()->json('datos.id');
        $a = Aviso::where('tipo', 'confirmacion')->firstOrFail();
        $avisos = app(AvisosService::class);
        $avisos->enviar($a->id);
        $avisos->enviar($a->id);
        $this->assertSame('enviada', $a->fresh()->estado);

        $recordatorio = Aviso::where('tipo', 'recordatorio')->where('revision_cita', 1)->firstOrFail();
        $nuevaFecha = Cita::find($id)->fecha->addDay()->format('Y-m-d');
        $this->postJson('/api/v1/citas/'.$id.'/reprogramar', ['fecha' => $nuevaFecha])->assertOk();
        $this->assertSame('descartada', $recordatorio->fresh()->estado);

        // Si se vuelve a marcar pendiente un recordatorio de revisión vieja, enviar() lo descarta.
        $recordatorio->update(['estado' => 'pendiente', 'fecha_programada' => now()]);
        $avisos->enviar($recordatorio->id);
        $this->assertSame('descartada', $recordatorio->fresh()->estado);

        // Reprogramación generó aviso de reprogramacion y nuevo recordatorio en revisión 2.
        $this->assertDatabaseHas('notificaciones', ['id_cita' => $id, 'revision_cita' => 2, 'tipo' => 'reprogramacion']);
        $vigente = Aviso::where('revision_cita', 2)->where('tipo', 'recordatorio')->firstOrFail();

        $this->postJson('/api/v1/citas/'.$id.'/cancelar')->assertOk();
        $this->assertSame('descartada', $vigente->fresh()->estado);
        $this->assertDatabaseHas('notificaciones', ['id_cita' => $id, 'revision_cita' => 3, 'tipo' => 'cancelacion', 'estado' => 'enviada']);
    }
}
