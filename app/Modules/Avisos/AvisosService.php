<?php

namespace App\Modules\Avisos;

use App\Models\Aviso;
use App\Models\CanalNotificacion;
use App\Models\Cita;
use App\Models\ConfiguracionEstudio;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

class AvisosService
{
    public function programar(Cita $c, string $evento = 'confirmacion'): void
    {
        $canales = CanalNotificacion::where('activo', true)->get();
        if ($canales->isEmpty()) {
            return;
        }

        $inicio = $c->fechaHoraInicio();
        $cfg = ConfiguracionEstudio::findOrFail(1);
        $tipos = [$evento => now()];
        if (in_array($evento, ['confirmacion', 'reprogramacion'], true) && $inicio) {
            $tipos['recordatorio'] = $inicio->subMinutes($cfg->anticipacion_recordatorio_min)->max(now());
        }

        foreach ($canales as $canal) {
            foreach ($tipos as $tipo => $fecha) {
                $a = Aviso::firstOrCreate(
                    [
                        'id_cita' => $c->id,
                        'revision_cita' => $c->numero_revision,
                        'tipo' => $tipo,
                        'id_canal' => $canal->id,
                    ],
                    [
                        'fecha_programada' => $fecha,
                        'estado' => 'pendiente',
                    ]
                );
                if ($tipo !== 'recordatorio') {
                    DB::afterCommit(fn () => EnviarAviso::dispatch($a->id));
                }
            }
        }
    }

    public function invalidar(Cita $c): void
    {
        Aviso::where('id_cita', $c->id)
            ->where('estado', 'pendiente')
            ->update(['estado' => 'descartada']);
    }

    public function enviar(int $id): void
    {
        $referencia = Aviso::find($id);
        if (! $referencia) {
            return;
        }
        DB::transaction(function () use ($referencia) {
            $c = Cita::with(['servicios', 'cliente.persona.usuario'])->lockForUpdate()->findOrFail($referencia->id_cita);
            $a = Aviso::with('canal')->lockForUpdate()->findOrFail($referencia->id);
            if ($a->estado !== 'pendiente' || $a->fecha_programada->isFuture()) {
                return;
            }
            if (! $a->canal || ! $a->canal->activo) {
                $a->update(['estado' => 'descartada']);

                return;
            }

            $inicio = $c->fechaHoraInicio();
            if ($a->tipo === 'cancelacion') {
                if ($c->estado !== 'cancelada' || $c->numero_revision !== $a->revision_cita) {
                    $a->update(['estado' => 'descartada']);

                    return;
                }
            } else {
                if ($c->estado !== 'confirmada' || $c->numero_revision !== $a->revision_cita || ! $inicio || ! $inicio->isFuture()) {
                    $a->update(['estado' => 'descartada']);

                    return;
                }
            }

            if ($a->canal->codigo !== 'correo') {
                $a->update(['estado' => 'descartada']);

                return;
            }

            $correo = $c->cliente->persona->correo_contacto ?? $c->cliente->persona->usuario?->correo;
            if (! $correo) {
                $a->update(['estado' => 'descartada']);

                return;
            }

            $asunto = match ($a->tipo) {
                'confirmacion' => 'Confirmación de cita',
                'reprogramacion' => 'Reprogramación de cita',
                'cancelacion' => 'Cancelación de cita',
                default => 'Recordatorio de cita',
            };
            $cuerpo = $a->tipo === 'cancelacion'
                ? 'Su cita en '.config('app.name', 'MiliBrows Studio').' del '.$c->fecha->format('Y-m-d').' ha sido cancelada.'
                : 'Su cita en '.config('app.name', 'MiliBrows Studio').' está confirmada para '.$inicio->format('Y-m-d H:i').' ('.config('app.timezone').').';

            try {
                Mail::raw($cuerpo, fn ($m) => $m->to($correo)->subject($asunto));
                $a->update(['estado' => 'enviada', 'fecha_envio' => now()]);
            } catch (\Throwable $error) {
                report($error);
                $a->update(['estado' => 'fallida']);
            }
        }, 3);
    }
}
