<?php

namespace App\Modules\Fidelizacion;

use App\Http\Controllers\Controller;
use App\Models\Cita;
use App\Models\ConfiguracionEstudio;
use App\Models\MotivoDescuento;
use App\Models\MovimientoPuntos;
use App\Models\NivelFidelizacion;
use App\Support\Api;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class FidelizacionController extends Controller
{
    public function niveles()
    {
        return [
            'datos' => NivelFidelizacion::orderBy('puntos_minimos')->get(),
            'monto_por_punto' => ConfiguracionEstudio::findOrFail(1)->monto_por_punto,
        ];
    }

    public function crearNivel(Request $r)
    {
        $d = $r->validate([
            'nombre' => 'required|string|max:100|unique:niveles_fidelizacion,nombre',
            'puntos_minimos' => 'required|integer|min:1|max:1000000000|unique:niveles_fidelizacion,puntos_minimos',
            'porcentaje_descuento' => 'required|numeric|decimal:0,2|between:0,100',
            'activo' => 'sometimes|boolean',
        ]);

        $nivel = NivelFidelizacion::create($d);

        return response()->json(['datos' => $nivel->fresh()], 201);
    }

    public function actualizarNivel(Request $r, int $id)
    {
        $nivel = NivelFidelizacion::findOrFail($id);
        $d = $r->validate([
            'nombre' => ['sometimes', 'required', 'string', 'max:100', Rule::unique('niveles_fidelizacion', 'nombre')->ignore($nivel->id)],
            'puntos_minimos' => ['sometimes', 'required', 'integer', 'min:0', 'max:1000000000', Rule::unique('niveles_fidelizacion', 'puntos_minimos')->ignore($nivel->id)],
            'porcentaje_descuento' => 'sometimes|required|numeric|decimal:0,2|between:0,100',
            'activo' => 'sometimes|boolean',
        ]);

        if ($nivel->puntos_minimos === 0) {
            if (array_key_exists('puntos_minimos', $d) && (int) $d['puntos_minimos'] !== 0) {
                abort(422, 'El nivel inicial debe conservar 0 puntos mínimos.');
            }
            if (array_key_exists('activo', $d) && ! (bool) $d['activo']) {
                abort(422, 'El nivel inicial debe permanecer activo.');
            }
        } elseif (array_key_exists('puntos_minimos', $d) && (int) $d['puntos_minimos'] === 0) {
            abort(422, 'Ya existe un nivel inicial con 0 puntos mínimos.');
        }

        $nivel->update($d);

        return ['datos' => $nivel->fresh()];
    }

    public function eliminarNivel(int $id)
    {
        DB::transaction(function () use ($id) {
            $nivel = NivelFidelizacion::lockForUpdate()->findOrFail($id);
            if ($nivel->puntos_minimos === 0) {
                abort(409, 'El nivel inicial (0 puntos) no se puede eliminar.');
            }
            if (Cita::where('id_nivel', $nivel->id)->exists()) {
                abort(409, 'No se puede eliminar este nivel porque tiene citas registradas. Puedes desactivarlo.');
            }
            $nivel->delete();
        }, 3);

        return response()->noContent();
    }

    public function motivosDescuento(Request $r)
    {
        $r->validate(['solo_activos' => 'sometimes|boolean']);
        $q = MotivoDescuento::query()
            ->when($r->boolean('solo_activos'), fn ($q) => $q->where('activo', true))
            ->orderBy('nombre');

        return ['datos' => $q->get()];
    }

    public function guardarMotivoDescuento(Request $r, ?int $id = null)
    {
        $p = $id ? 'sometimes' : 'required';
        $d = $r->validate([
            'nombre' => [$p, 'required', 'string', 'max:255', Rule::unique('motivos_descuento', 'nombre')->ignore($id)],
            'activo' => 'sometimes|boolean',
        ]);
        $m = $id ? MotivoDescuento::findOrFail($id) : new MotivoDescuento;
        $m->fill($d)->save();

        return response()->json(['datos' => $m->fresh()], $id ? 200 : 201);
    }

    public function movimientosPuntos(Request $r)
    {
        $r->validate([
            'id_cliente' => 'nullable|integer',
            'tipo' => 'nullable|in:ganado,reversion,ajuste',
        ]);
        $q = MovimientoPuntos::with([
            'cliente.persona',
            'cobro' => fn ($q) => $q->select('id', 'id_cita', 'importe', 'fecha_cobro')->with('anulacion'),
        ])
            ->when($r->id_cliente, fn ($q) => $q->where('id_cliente', $r->id_cliente))
            ->when($r->tipo, fn ($q) => $q->where('tipo', $r->tipo))
            ->orderByDesc('id');

        return Api::pagina($q);
    }

    public function ajustarPuntos(Request $r, FidelizacionService $fidelizacion)
    {
        $d = $r->validate([
            'id_cliente' => 'required|integer|exists:clientes,id',
            'puntos' => 'required|integer|not_in:0|between:-1000000,1000000',
            'motivo' => 'required|string|max:2000',
        ]);
        $m = $fidelizacion->ajustar($r->user(), $d);

        return response()->json(['datos' => $m], 201);
    }
}
