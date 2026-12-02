<?php

namespace App\Modules\Inventario;

use App\Models\AsignacionInsumo;
use App\Models\Empleado;
use App\Models\EntregaInsumo;
use App\Models\Insumo;
use App\Models\MovimientoInventario;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class InventarioService
{
    public function mover(User $u, array $d): MovimientoInventario
    {
        return DB::transaction(function () use ($u, $d) {
            $i = Insumo::lockForUpdate()->findOrFail($d['id_insumo']);
            abort_unless($i->activo, 409, 'Insumo inactivo.');
            $variacion = (int) $d['variacion_cantidad'];
            abort_unless($variacion !== 0, 422, 'La variación debe ser distinta de cero.');
            abort_if(in_array($d['tipo_movimiento'], ['entrada', 'devolucion'], true) && $variacion < 0, 422, 'Una entrada o devolución debe ser positiva.');
            abort_if($d['tipo_movimiento'] === 'salida' && $variacion > 0, 422, 'Una salida debe ser negativa.');

            $antes = (int) $i->existencias_actuales;
            $despues = $antes + $variacion;
            abort_unless($despues >= 0 && $despues <= 2147483647, 409, 'Existencias insuficientes o fuera de rango.');

            $movimiento = MovimientoInventario::create([
                'id_insumo' => $i->id,
                'id_usuario_creador' => $u->id,
                'tipo_movimiento' => $d['tipo_movimiento'],
                'variacion_cantidad' => $variacion,
                'existencias_despues' => $despues,
                'motivo' => trim($d['motivo']),
                'fecha_creacion' => now(),
            ]);
            $i->update(['existencias_actuales' => $despues]);

            return $movimiento;
        }, 3);
    }

    public function entregar(User $u, array $d): EntregaInsumo
    {
        return DB::transaction(function () use ($u, $d) {
            $e = Empleado::with('usuario.roles')->findOrFail($d['id_empleado']);
            abort_unless($e->activo && $e->usuario->activo && $e->usuario->es('estilista'), 422, 'Estilista no habilitada.');

            $items = collect($d['items']);
            $idsInsumos = $items->pluck('id_insumo')->unique()->sort()->values()->all();
            $insumos = Insumo::whereIn('id', $idsInsumos)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            abort_unless($insumos->count() === count($idsInsumos), 422, 'Uno o más insumos no existen.');

            $observacion = isset($d['observacion']) && trim((string) $d['observacion']) !== ''
                ? trim((string) $d['observacion'])
                : null;

            $entrega = EntregaInsumo::create([
                'id_empleado' => $e->id,
                'id_usuario_creador' => $u->id,
                'observacion' => $observacion,
            ]);

            $ahora = now();
            foreach ($items as $item) {
                $i = $insumos[$item['id_insumo']];
                abort_unless($i->activo, 409, 'Insumo inactivo.');
                $cantidad = (int) $item['cantidad'];
                $despues = (int) $i->existencias_actuales - $cantidad;
                abort_if($despues < 0, 409, 'Existencias insuficientes para la entrega.');

                $movimiento = MovimientoInventario::create([
                    'id_insumo' => $i->id,
                    'id_usuario_creador' => $u->id,
                    'tipo_movimiento' => 'salida',
                    'variacion_cantidad' => -$cantidad,
                    'existencias_despues' => $despues,
                    'motivo' => $observacion ? 'Entrega a empleado: '.$observacion : 'Entrega a empleado',
                    'fecha_creacion' => $ahora,
                ]);
                $i->update(['existencias_actuales' => $despues]);
                $i->existencias_actuales = $despues;

                AsignacionInsumo::create([
                    'id_movimiento' => $movimiento->id,
                    'id_entrega' => $entrega->id,
                    'estado' => 'en_uso',
                    'fecha_cierre' => null,
                    'id_movimiento_devolucion' => null,
                ]);
            }

            return $entrega->load([
                'empleado.usuario.persona',
                'asignaciones.movimientoSalida.insumo',
                'asignaciones.movimientoDevolucion',
            ]);
        }, 3);
    }

    public function agotar(User $u, int $idMovimiento): AsignacionInsumo
    {
        return DB::transaction(function () use ($u, $idMovimiento) {
            $a = AsignacionInsumo::with('entrega')->lockForUpdate()->findOrFail($idMovimiento);
            abort_unless($u->es('administracion') || $u->empleado?->id === $a->entrega->id_empleado, 403);
            if ($a->estado === 'en_uso') {
                $a->update(['estado' => 'agotado', 'fecha_cierre' => now()]);
            } elseif ($a->estado !== 'agotado') {
                abort(409, 'La asignación ya fue cerrada con otro estado.');
            }

            return $a->fresh(['entrega.empleado.usuario.persona', 'movimientoSalida.insumo', 'movimientoDevolucion']);
        }, 3);
    }

    public function devolver(User $u, int $idMovimiento, ?int $cantidad = null, ?string $motivo = null): AsignacionInsumo
    {
        return DB::transaction(function () use ($u, $idMovimiento, $cantidad, $motivo) {
            $a = AsignacionInsumo::with(['entrega', 'movimientoSalida'])->lockForUpdate()->findOrFail($idMovimiento);
            abort_unless($u->es('administracion'), 403);
            abort_unless($a->estado === 'en_uso', 409, 'Solo se puede devolver una asignación en uso.');

            $entregada = abs((int) $a->movimientoSalida->variacion_cantidad);
            $cantDevolver = $cantidad ?? $entregada;
            abort_unless($cantDevolver >= 1 && $cantDevolver <= $entregada, 422, 'La cantidad devuelta debe estar entre 1 y la cantidad entregada.');

            $insumo = Insumo::lockForUpdate()->findOrFail($a->movimientoSalida->id_insumo);
            $despues = (int) $insumo->existencias_actuales + $cantDevolver;
            abort_unless($despues <= 2147483647, 409, 'Existencias fuera de rango.');

            $ahora = now();
            $movDev = MovimientoInventario::create([
                'id_insumo' => $insumo->id,
                'id_usuario_creador' => $u->id,
                'tipo_movimiento' => 'devolucion',
                'variacion_cantidad' => $cantDevolver,
                'existencias_despues' => $despues,
                'motivo' => $motivo && trim($motivo) !== '' ? trim($motivo) : 'Devolución de insumo asignado',
                'fecha_creacion' => $ahora,
            ]);
            $insumo->update(['existencias_actuales' => $despues]);

            $a->update([
                'estado' => 'devuelto',
                'fecha_cierre' => $ahora,
                'id_movimiento_devolucion' => $movDev->id,
            ]);

            return $a->fresh(['entrega.empleado.usuario.persona', 'movimientoSalida.insumo', 'movimientoDevolucion']);
        }, 3);
    }

    public function marcarPerdido(User $u, int $idMovimiento): AsignacionInsumo
    {
        return DB::transaction(function () use ($u, $idMovimiento) {
            $a = AsignacionInsumo::with('entrega')->lockForUpdate()->findOrFail($idMovimiento);
            abort_unless($u->es('administracion'), 403);
            abort_unless($a->estado === 'en_uso', 409, 'Solo se puede marcar como perdida una asignación en uso.');

            $a->update(['estado' => 'perdido', 'fecha_cierre' => now()]);

            return $a->fresh(['entrega.empleado.usuario.persona', 'movimientoSalida.insumo', 'movimientoDevolucion']);
        }, 3);
    }
}
