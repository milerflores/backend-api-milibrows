<?php

namespace App\Modules\Inventario;

use App\Http\Controllers\Controller;
use App\Models\AsignacionInsumo;
use App\Models\CategoriaInventario;
use App\Models\EntregaInsumo;
use App\Models\Insumo;
use App\Models\MovimientoInventario;
use App\Support\Api;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class InventarioController extends Controller
{
    public function insumos(Request $r)
    {
        $r->validate(['requiere_reposicion' => 'sometimes|boolean']);

        return Api::pagina(
            Insumo::with('categoria')
                ->when($r->boolean('requiere_reposicion'), fn ($q) => $q->whereColumn('existencias_actuales', '<=', 'existencias_minimas'))
                ->orderBy('nombre')
        ) + ['categorias' => CategoriaInventario::orderBy('nombre')->get()];
    }

    public function detalle(int $id)
    {
        return ['datos' => Insumo::with('categoria')->findOrFail($id)];
    }

    public function guardarInsumo(Request $r, ?int $id = null)
    {
        $p = $id ? 'sometimes' : 'required';
        $d = $r->validate([
            'nombre' => [$p, 'required', 'string', 'max:255', Rule::unique('insumos', 'nombre')->ignore($id)],
            'id_categoria' => "$p|integer|exists:categorias_inventario,id",
            'existencias_minimas' => 'sometimes|integer|min:0|max:2147483647',
            'activo' => 'sometimes|boolean',
            'existencias_actuales' => 'prohibited',
        ]);
        $i = $id ? Insumo::findOrFail($id) : new Insumo;
        $i->fill($d)->save();

        return response()->json(['datos' => $i->fresh('categoria')], $id ? 200 : 201);
    }

    public function eliminarInsumo(int $id)
    {
        DB::transaction(function () use ($id) {
            $i = Insumo::lockForUpdate()->findOrFail($id);
            if (MovimientoInventario::where('id_insumo', $i->id)->exists()) {
                abort(409, 'No se puede eliminar este insumo porque tiene movimientos o asignaciones registradas. Puedes desactivarlo.');
            }
            $i->delete();
        }, 3);

        return response()->noContent();
    }

    public function movimientos(Request $r)
    {
        $r->validate([
            'id_insumo' => 'nullable|integer',
            'tipo_movimiento' => 'nullable|in:entrada,salida,devolucion,ajuste',
        ]);

        return Api::pagina(
            MovimientoInventario::with('insumo:id,nombre')
                ->when($r->id_insumo, fn ($q) => $q->where('id_insumo', $r->id_insumo))
                ->when($r->tipo_movimiento, fn ($q) => $q->where('tipo_movimiento', $r->tipo_movimiento))
                ->orderByDesc('id')
        );
    }

    public function mover(Request $r, InventarioService $inventario)
    {
        $d = $r->validate([
            'id_insumo' => 'required|integer|exists:insumos,id',
            'tipo_movimiento' => 'required|in:entrada,salida,devolucion,ajuste',
            'variacion_cantidad' => 'required|integer|not_in:0|between:-1000000000,1000000000',
            'motivo' => 'required|string|max:2000',
        ]);
        $m = $inventario->mover($r->user(), $d);

        return response()->json(['datos' => $m], 201);
    }

    public function entregas(Request $r)
    {
        $r->validate(['id_empleado' => 'nullable|integer']);
        $q = EntregaInsumo::with([
            'empleado.usuario.persona',
            'asignaciones.movimientoSalida.insumo',
            'asignaciones.movimientoDevolucion',
        ]);
        if (! $r->user()->es('administracion')) {
            $q->where('id_empleado', $r->user()->empleado?->id ?? 0);
        } elseif ($r->filled('id_empleado')) {
            $q->where('id_empleado', $r->id_empleado);
        }

        $pagina = Api::pagina($q->orderByDesc('id'));
        $pagina['datos'] = collect($pagina['datos'])->map(fn (EntregaInsumo $e) => $this->presentarEntrega($e));

        return $pagina;
    }

    public function crearEntrega(Request $r, InventarioService $inventario)
    {
        $d = $r->validate([
            'id_empleado' => 'required|integer|exists:empleados,id',
            'observacion' => 'nullable|string|max:255',
            'items' => 'required|array|min:1|max:50',
            'items.*.id_insumo' => 'required|integer|distinct|exists:insumos,id',
            'items.*.cantidad' => 'required|integer|min:1|max:1000000000',
        ]);
        $entrega = $inventario->entregar($r->user(), $d);

        return response()->json(['datos' => $this->presentarEntrega($entrega)], 201);
    }

    public function asignaciones(Request $r)
    {
        $r->validate([
            'id_empleado' => 'nullable|integer',
            'estado' => 'nullable|in:en_uso,agotado,devuelto,perdido',
        ]);
        $q = AsignacionInsumo::with([
            'entrega.empleado.usuario.persona',
            'movimientoSalida.insumo',
            'movimientoDevolucion',
        ]);
        if (! $r->user()->es('administracion')) {
            $idEmp = $r->user()->empleado?->id ?? 0;
            $q->whereHas('entrega', fn ($q) => $q->where('id_empleado', $idEmp));
        } elseif ($r->filled('id_empleado')) {
            $q->whereHas('entrega', fn ($q) => $q->where('id_empleado', $r->id_empleado));
        }

        $pagina = Api::pagina(
            $q->when($r->estado, fn ($q) => $q->where('estado', $r->estado))
                ->orderByDesc('id_movimiento')
        );
        $pagina['datos'] = collect($pagina['datos'])->map(fn (AsignacionInsumo $a) => $this->presentarAsignacion($a));

        return $pagina;
    }

    public function agotar(Request $r, int $idMovimiento, InventarioService $inventario)
    {
        return ['datos' => $this->presentarAsignacion($inventario->agotar($r->user(), $idMovimiento))];
    }

    public function devolver(Request $r, int $idMovimiento, InventarioService $inventario)
    {
        $d = $r->validate([
            'cantidad' => 'nullable|integer|min:1|max:1000000000',
            'motivo' => 'nullable|string|max:2000',
        ]);

        return ['datos' => $this->presentarAsignacion($inventario->devolver($r->user(), $idMovimiento, $d['cantidad'] ?? null, $d['motivo'] ?? null))];
    }

    public function marcarPerdido(Request $r, int $idMovimiento, InventarioService $inventario)
    {
        return ['datos' => $this->presentarAsignacion($inventario->marcarPerdido($r->user(), $idMovimiento))];
    }

    private function presentarEntrega(EntregaInsumo $e): array
    {
        return [
            'id' => $e->id,
            'id_empleado' => $e->id_empleado,
            'id_usuario_creador' => $e->id_usuario_creador,
            'observacion' => $e->observacion,
            'fecha_creacion' => $e->fecha_creacion?->toIso8601String(),
            'empleado' => [
                'id' => $e->id_empleado,
                'nombre_completo' => $e->empleado?->usuario?->persona?->nombre_completo ?? '',
            ],
            'asignaciones' => $e->asignaciones->map(fn (AsignacionInsumo $a) => $this->presentarAsignacion($a))->values()->all(),
        ];
    }

    private function presentarAsignacion(AsignacionInsumo $a): array
    {
        $salida = $a->movimientoSalida;
        $entrega = $a->entrega;

        return [
            'id_movimiento' => $a->id_movimiento,
            'id_entrega' => $a->id_entrega,
            'id_empleado' => $entrega?->id_empleado,
            'id_insumo' => $salida?->id_insumo,
            'cantidad_entregada' => $salida ? abs((int) $salida->variacion_cantidad) : 0,
            'fecha_entrega' => $salida?->fecha_creacion?->toIso8601String(),
            'estado' => $a->estado,
            'fecha_cierre' => $a->fecha_cierre?->toIso8601String(),
            'id_movimiento_devolucion' => $a->id_movimiento_devolucion,
            'cantidad_devuelta' => $a->movimientoDevolucion ? (int) $a->movimientoDevolucion->variacion_cantidad : null,
            'insumo' => $salida?->insumo,
            'empleado' => $entrega ? [
                'id' => $entrega->id_empleado,
                'nombre_completo' => $entrega->empleado?->usuario?->persona?->nombre_completo ?? '',
            ] : null,
        ];
    }
}
