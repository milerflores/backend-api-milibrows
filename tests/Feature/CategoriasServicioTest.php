<?php

namespace Tests\Feature;

use App\Models\CategoriaServicio;
use App\Models\Servicio;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Soporte;
use Tests\TestCase;

class CategoriasServicioTest extends TestCase
{
    use RefreshDatabase, Soporte;

    private function administrador(): void
    {
        $u = $this->usuario('administracion');
        $this->activarMfaConfirmado($u);
        $this->actingAs($u)->withSession(['mfa_usuario' => $u->id]);
    }

    public function test_administracion_gestiona_categorias_y_las_asigna_a_servicios(): void
    {
        $this->administrador();

        $cejas = $this->postJson('/api/v1/administracion/categorias-servicio', ['nombre' => 'Cejas', 'orden' => 2])
            ->assertCreated()->assertJsonPath('datos.nombre', 'Cejas')->assertJsonPath('datos.servicios_count', 0)->json('datos.id');
        $pestanas = $this->postJson('/api/v1/administracion/categorias-servicio', ['nombre' => 'Pestañas', 'orden' => 1])
            ->assertCreated()->json('datos.id');
        $this->postJson('/api/v1/administracion/categorias-servicio', ['nombre' => 'Cejas'])
            ->assertUnprocessable()->assertJsonValidationErrors('nombre', 'errores');

        $id = $this->postJson('/api/v1/administracion/servicios', [
            'id_categoria' => $cejas, 'nombre' => 'Perfilado', 'precio' => 35, 'duracion_minutos' => 30,
        ])->assertCreated()->assertJsonPath('datos.id_categoria', $cejas)->json('datos.id');
        $this->postJson('/api/v1/administracion/servicios', [
            'id_categoria' => 9999, 'nombre' => 'Otro', 'precio' => 35, 'duracion_minutos' => 30,
        ])->assertUnprocessable()->assertJsonValidationErrors('id_categoria', 'errores');

        $this->getJson('/api/v1/administracion/categorias-servicio')->assertOk()
            ->assertJsonPath('datos.0.nombre', 'Pestañas')
            ->assertJsonPath('datos.1.nombre', 'Cejas')
            ->assertJsonPath('datos.1.servicios_count', 1);
        $this->getJson('/api/v1/administracion/servicios')->assertOk()
            ->assertJsonPath('datos.0.id_categoria', $cejas)
            ->assertJsonCount(2, 'categorias');

        $this->deleteJson('/api/v1/administracion/categorias-servicio/'.$cejas)->assertStatus(409);
        $this->patchJson('/api/v1/administracion/servicios/'.$id, ['id_categoria' => $pestanas])
            ->assertOk()->assertJsonPath('datos.id_categoria', $pestanas);
        $this->patchJson('/api/v1/administracion/categorias-servicio/'.$cejas, ['nombre' => 'Cejas y diseño', 'orden' => 0])
            ->assertOk()->assertJsonPath('datos.nombre', 'Cejas y diseño');
        $this->deleteJson('/api/v1/administracion/categorias-servicio/'.$cejas)->assertNoContent();

        $this->patchJson('/api/v1/administracion/servicios/'.$id, ['id_categoria' => null])
            ->assertOk()->assertJsonPath('datos.id_categoria', null);
        $this->assertNull(Servicio::findOrFail($id)->id_categoria);
    }

    public function test_catalogo_publico_incluye_categorias_y_servicios_sin_categoria(): void
    {
        $c = CategoriaServicio::create(['nombre' => 'Faciales', 'orden' => 1]);
        Servicio::create(['id_categoria' => $c->id, 'nombre' => 'Limpieza', 'precio' => 90, 'duracion_minutos' => 60]);
        Servicio::create(['nombre' => 'Sin grupo', 'precio' => 20, 'duracion_minutos' => 15]);

        $this->getJson('/api/v1/servicios')->assertOk()
            ->assertJsonPath('categorias.0.nombre', 'Faciales')
            ->assertJsonPath('datos.0.id_categoria', $c->id)
            ->assertJsonPath('datos.1.id_categoria', null);
    }

    public function test_solo_administracion_gestiona_categorias(): void
    {
        $this->actingAs($this->usuario('recepcion'))
            ->postJson('/api/v1/administracion/categorias-servicio', ['nombre' => 'Cejas'])->assertForbidden();
        $this->assertSame(0, CategoriaServicio::count());
    }
}
