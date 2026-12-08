<?php

namespace App\Modules\Caja;

use App\Models\AnulacionCobro;
use App\Models\Cita;
use App\Models\Cobro;
use App\Models\ConfiguracionEstudio;
use App\Models\MetodoPago;
use App\Models\MovimientoPuntos;
use App\Models\User;
use App\Support\Api;
use Illuminate\Support\Facades\DB;

class CajaService
{
    public function cobrar(User $u, array $d): array
    {
        return DB::transaction(function () use ($u, $d) {
            $cita = Cita::lockForUpdate()->findOrFail($d['id_cita']);
            abort_unless($cita->estado === 'completada', 409, 'Solo se puede cobrar una atención completada.');
            abort_unless(MetodoPago::where('id', $d['id_metodo_pago'])->where('activo', true)->exists(), 422, 'Método de pago inactivo.');

            $pagado = (float) Cobro::vigentes()
                ->where('id_cita', $cita->id)
                ->lockForUpdate()
                ->sum('importe');

            $total = (float) DB::table('servicios_cita as sc')
                ->leftJoin('descuentos_manuales_servicio as dm', 'dm.id_servicio_cita', '=', 'sc.id')
                ->where('sc.id_cita', $cita->id)
                ->where('sc.estado_servicio', 'realizado')
                ->selectRaw('COALESCE(SUM(sc.precio_lista - sc.monto_descuento_automatico - COALESCE(dm.monto, 0)), 0) as total')
                ->value('total');

            $importeCent = Api::unidades($d['importe']);
            $pagadoCent = Api::unidades($pagado);
            $totalCent = Api::unidades($total);
            abort_unless($importeCent > 0, 422, 'El importe debe ser mayor a cero.');
            abort_unless($totalCent > 0 && ($pagadoCent + $importeCent) <= $totalCent, 422, 'El pago excede el saldo pendiente de la cita.');

            $tasaCent = Api::unidades(ConfiguracionEstudio::findOrFail(1)->monto_por_punto);
            $cobro = Cobro::create([
                'id_cita' => $cita->id,
                'id_metodo_pago' => $d['id_metodo_pago'],
                'id_usuario_creador' => $u->id,
                'importe' => number_format($importeCent / 100, 2, '.', ''),
                'referencia_pago' => isset($d['referencia_pago']) && trim((string) $d['referencia_pago']) !== ''
                    ? trim((string) $d['referencia_pago'])
                    : null,
                'fecha_cobro' => now(),
            ]);

            $puntos = intdiv($pagadoCent + $importeCent, $tasaCent) - intdiv($pagadoCent, $tasaCent);
            MovimientoPuntos::create([
                'id_cliente' => $cita->id_cliente,
                'id_cobro' => $cobro->id,
                'id_usuario_creador' => $u->id,
                'tipo' => 'ganado',
                'puntos' => $puntos,
                'motivo' => null,
                'fecha_creacion' => now(),
            ]);

            return [$cobro->load(['metodo', 'anulacion']), $puntos];
        }, 3);
    }

    public function anular(User $u, int $idCobro, string $motivo): Cobro
    {
        $motivo = trim($motivo);
        abort_if($motivo === '', 422, 'Indique el motivo de la anulación.');

        return DB::transaction(function () use ($u, $idCobro, $motivo) {
            $idCita = Cobro::whereKey($idCobro)->value('id_cita');
            abort_unless($idCita, 404, 'Cobro no encontrado.');
            $cita = Cita::lockForUpdate()->findOrFail($idCita);
            $cobro = Cobro::lockForUpdate()->findOrFail($idCobro);
            abort_if(AnulacionCobro::where('id_cobro', $cobro->id)->lockForUpdate()->exists(), 409, 'El cobro ya fue anulado.');

            AnulacionCobro::create([
                'id_cobro' => $cobro->id,
                'id_usuario' => $u->id,
                'motivo' => $motivo,
            ]);

            $ganado = MovimientoPuntos::where('id_cobro', $cobro->id)
                ->where('tipo', 'ganado')
                ->first();

            if ($ganado) {
                MovimientoPuntos::create([
                    'id_cliente' => $cita->id_cliente,
                    'id_cobro' => $cobro->id,
                    'id_usuario_creador' => $u->id,
                    'tipo' => 'reversion',
                    'puntos' => -$ganado->puntos,
                    'motivo' => $motivo,
                    'fecha_creacion' => now(),
                ]);

                $pagadoRestanteCent = Api::unidades(
                    (float) Cobro::vigentes()->where('id_cita', $cita->id)->lockForUpdate()->sum('importe')
                );
                $tasaCent = Api::unidades(ConfiguracionEstudio::findOrFail(1)->monto_por_punto);
                $netoCita = (int) MovimientoPuntos::whereIn('id_cobro', Cobro::select('id')->where('id_cita', $cita->id))->sum('puntos');
                $esperado = intdiv($pagadoRestanteCent, $tasaCent);
                $ajuste = $esperado - $netoCita;

                if ($ajuste !== 0) {
                    MovimientoPuntos::create([
                        'id_cliente' => $cita->id_cliente,
                        'id_cobro' => $cobro->id,
                        'id_usuario_creador' => $u->id,
                        'tipo' => 'ajuste',
                        'puntos' => $ajuste,
                        'motivo' => 'Reajuste del redondeo acumulado al anular un pago parcial',
                        'fecha_creacion' => now(),
                    ]);
                }
            }

            return $cobro->fresh(['metodo', 'anulacion']);
        }, 3);
    }
}
