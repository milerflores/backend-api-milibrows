<?php

namespace App\Modules\Agenda;

use Illuminate\Http\Resources\Json\JsonResource;

class CitaResource extends JsonResource
{
    public function toArray($request): array
    {
        $servicios = $this->relationLoaded('servicios')
            ? $this->servicios
            : $this->servicios()->with(['servicio', 'empleado.usuario.persona', 'descuentoManual.motivo', 'nota'])->get();
        $cobros = $this->relationLoaded('cobros')
            ? $this->cobros
            : $this->cobros()->with(['metodo', 'anulacion'])->get();
        $esPersonal = $request->user()?->es('administracion', 'recepcion', 'estilista') ?? false;

        $totalRealizado = (float) $servicios->where('estado_servicio', 'realizado')->sum(fn ($s) => (float) $s->precio_final);
        $totalPagado = (float) $cobros->filter(fn ($co) => ! $co->anulado)->sum('importe');
        $saldo = max(0.0, round($totalRealizado - $totalPagado, 2));

        $inicio = $this->fechaHoraInicio();
        $fin = $this->fechaHoraFin();

        $d = [
            'id' => $this->id,
            'id_cliente' => $this->id_cliente,
            'id_nivel' => $this->id_nivel,
            'nivel' => $this->nivel ? [
                'id' => $this->nivel->id,
                'nombre' => $this->nivel->nombre,
                'porcentaje_descuento' => $this->nivel->porcentaje_descuento,
            ] : null,
            'fecha' => $this->fecha->format('Y-m-d'),
            'fecha_inicio' => $inicio?->toIso8601String(),
            'fecha_fin' => $fin?->toIso8601String(),
            'origen' => $this->origen,
            'estado' => $this->estado,
            'numero_revision' => $this->numero_revision,
            'servicios' => $servicios->map(function ($s) use ($esPersonal) {
                $linea = [
                    'id' => $s->id,
                    'id_cita' => $s->id_cita,
                    'id_servicio' => $s->id_servicio,
                    'nombre_servicio' => $s->servicio?->nombre,
                    'id_empleado' => $s->id_empleado,
                    'estilista' => $s->empleado?->usuario?->persona?->nombre_completo,
                    'precio_lista' => $s->precio_lista,
                    'monto_descuento_automatico' => $s->monto_descuento_automatico,
                    'precio_final' => $s->precio_final,
                    'duracion_minutos' => $s->duracion_minutos,
                    'hora_inicio' => substr((string) $s->hora_inicio, 0, 5),
                    'fecha_inicio_real' => $s->fecha_inicio_real?->toIso8601String(),
                    'fecha_fin_real' => $s->fecha_fin_real?->toIso8601String(),
                    'estado_servicio' => $s->estado_servicio,
                    'motivo_estado_servicio' => $s->motivo_estado_servicio,
                    'descuento_manual' => $s->descuentoManual ? [
                        'monto' => $s->descuentoManual->monto,
                        'id_motivo_descuento' => $s->descuentoManual->id_motivo_descuento,
                        'motivo' => $s->descuentoManual->motivo?->nombre,
                        'nota' => $s->descuentoManual->nota,
                        'fecha_creacion' => $s->descuentoManual->fecha_creacion?->toIso8601String(),
                    ] : null,
                ];
                if ($esPersonal) {
                    $linea['nota'] = $s->nota ? [
                        'descripcion_tratamiento' => $s->nota->descripcion_tratamiento,
                        'observaciones' => $s->nota->observaciones,
                        'fecha_creacion' => $s->nota->fecha_creacion?->toIso8601String(),
                        'fecha_actualizacion' => $s->nota->fecha_actualizacion?->toIso8601String(),
                    ] : null;
                }

                return $linea;
            })->values(),
            'cobros' => $cobros->map(fn ($co) => [
                'id' => $co->id,
                'id_metodo_pago' => $co->id_metodo_pago,
                'metodo' => $co->metodo?->nombre,
                'importe' => $co->importe,
                'fecha_cobro' => $co->fecha_cobro?->toIso8601String(),
                'referencia_pago' => $co->referencia_pago,
                'anulado' => $co->anulado,
                'anulacion' => $co->anulacion ? [
                    'id_usuario' => $co->anulacion->id_usuario,
                    'motivo' => $co->anulacion->motivo,
                    'fecha_creacion' => $co->anulacion->fecha_creacion?->toIso8601String(),
                ] : null,
            ])->values(),
            'total_realizado' => number_format($totalRealizado, 2, '.', ''),
            'total_pagado' => number_format($totalPagado, 2, '.', ''),
            'saldo_pendiente' => number_format($saldo, 2, '.', ''),
        ];

        if ($esPersonal) {
            $d['cliente'] = $this->cliente?->persona;
            $d['historial'] = $this->historial;
        }

        return $d;
    }
}
