<?php

namespace App\Modules\Agenda;

use App\Http\Controllers\Controller;
use App\Models\CategoriaServicio;
use App\Models\Cita;
use App\Models\Empleado;
use App\Models\Servicio;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;

class AgendaController extends Controller
{
    public function catalogo()
    {
        return [
            'datos' => Servicio::where('activo', true)->orderBy('nombre')->get(),
            'categorias' => CategoriaServicio::ordenadas()->get(['id', 'nombre', 'orden']),
        ];
    }

    public function estilistas()
    {
        $empleados = Empleado::with(['usuario.roles', 'usuario.persona', 'servicios'])
            ->where('activo', true)
            ->where('admite_reservas', true)
            ->get()
            ->filter(fn (Empleado $e) => $e->usuario?->activo && $e->usuario->es('estilista'))
            ->sortBy(fn (Empleado $e) => $e->usuario?->persona?->nombre_completo ?? '')
            ->values()
            ->map(fn (Empleado $e) => [
                'id' => $e->id,
                'nombre_completo' => $e->usuario->persona?->nombre_completo ?? '',
                'imagen_url' => $e->imagen_url,
                'ids_servicios' => $e->servicios
                    ->filter(fn (Servicio $s) => $s->activo)
                    ->pluck('id')
                    ->values()
                    ->all(),
            ]);

        return ['datos' => $empleados];
    }

    /** Límite de servicios por cita nueva; reprogramar y completar no lo aplican para respetar citas previas. */
    public static function maxServicios(): int
    {
        return (int) config('milibrows.max_servicios_cita');
    }

    private static function mensajeMaxServicios(string $campo): array
    {
        $max = self::maxServicios();

        return [$campo.'.max' => $max === 1
            ? 'Una cita puede incluir como máximo 1 servicio.'
            : "Una cita puede incluir como máximo {$max} servicios."];
    }

    private function esAdminHabilitado(Request $r): bool
    {
        $u = $r->user('sanctum');
        if (! $u || ! $u->activo || ! $u->es('administracion')) {
            return false;
        }
        if ($u->empleado && ! $u->empleado->activo) {
            return false;
        }

        return $r->hasSession()
            && $u->tieneSegundoFactorConfirmado()
            && (int) $r->session()->get('mfa_usuario') === $u->id;
    }

    public function imagenEstilista(Request $r, int $id)
    {
        $e = Empleado::with('usuario.roles')->findOrFail($id);
        $esAdmin = $this->esAdminHabilitado($r);
        $esPublica = $e->activo && $e->admite_reservas && ($e->usuario?->activo ?? false) && $e->usuario->es('estilista');
        abort_unless($esAdmin || $esPublica, 404);
        abort_unless($e->imagen_ruta && Storage::disk(config('milibrows.disco_imagenes'))->exists($e->imagen_ruta), 404);

        return Storage::disk(config('milibrows.disco_imagenes'))->response($e->imagen_ruta, null, [
            'Cache-Control' => 'public, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function imagen(Request $r, int $id)
    {
        $s = Servicio::findOrFail($id);
        $esAdmin = $this->esAdminHabilitado($r);
        abort_unless($esAdmin || $s->activo, 404);
        abort_unless($s->imagen_ruta && Storage::disk(config('milibrows.disco_imagenes'))->exists($s->imagen_ruta), 404);

        return Storage::disk(config('milibrows.disco_imagenes'))->response($s->imagen_ruta, null, [
            'Cache-Control' => 'public, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function disponibilidad(Request $r, Disponibilidad $disponibilidad)
    {
        $d = $r->validate([
            'fecha' => 'required|date_format:Y-m-d|after_or_equal:today',
            'ids_servicios' => 'required|array|min:1|max:'.self::maxServicios(),
            'ids_servicios.*' => 'required|integer|distinct|exists:servicios,id',
            'id_empleado' => 'nullable|integer|exists:empleados,id',
        ], self::mensajeMaxServicios('ids_servicios'));
        $duracion = $disponibilidad->servicios($d['ids_servicios'])->sum('duracion_minutos');

        return ['datos' => $disponibilidad->consultar($d['ids_servicios'], CarbonImmutable::parse($d['fecha']), $duracion, $d['id_empleado'] ?? null)];
    }

    public function disponibilidadReprogramacion(Request $r, int $id, Disponibilidad $disponibilidad)
    {
        $c = Cita::with('servicios')->findOrFail($id);
        Gate::authorize('reprogramar', $c);
        abort_unless($c->estado === 'confirmada', 409, 'La cita ya tiene un estado final.');
        $inicio = $c->fechaHoraInicio();
        abort_if($r->user()->es('cliente') && (! $inicio || ! $inicio->isFuture()), 409, 'Solo puede modificar citas futuras.');
        $d = $r->validate([
            'fecha' => 'required|date_format:Y-m-d|after_or_equal:today',
            'id_empleado' => 'nullable|integer|exists:empleados,id',
            'id_servicio_cita' => 'nullable|integer',
        ]);
        $servicios = $d['id_servicio_cita'] ?? null
            ? $c->servicios->where('id', $d['id_servicio_cita'])
            : $c->servicios->whereIn('estado_servicio', ['pendiente', 'en_proceso']);
        abort_if($servicios->isEmpty(), 404, 'No hay servicios disponibles para reprogramar.');

        return ['datos' => $disponibilidad->consultar(
            $servicios->pluck('id_servicio')->all(),
            CarbonImmutable::parse($d['fecha']),
            $servicios->sum('duracion_minutos'),
            $d['id_empleado'] ?? null,
            $c->id
        )];
    }

    public function crear(Request $r, AgendaService $agenda)
    {
        abort_unless($r->user()->es('administracion', 'recepcion', 'cliente'), 403);
        $d = $r->validate([
            'fecha' => 'required|date_format:Y-m-d|after_or_equal:today',
            'id_cliente' => 'sometimes|integer|exists:clientes,id',
            'origen' => 'sometimes|in:web,recepcion,whatsapp,otro',
            'servicios' => 'required|array|min:1|max:'.self::maxServicios(),
            'servicios.*.id_servicio' => 'required|integer|exists:servicios,id',
            'servicios.*.id_empleado' => 'required|integer|exists:empleados,id',
            'servicios.*.hora_inicio' => 'required|date_format:H:i',
        ], self::mensajeMaxServicios('servicios'));
        if ($r->user()->es('cliente')) {
            abort_unless($r->user()->hasVerifiedEmail(), 403, 'Verifica tu correo para poder reservar. Revisa tu bandeja de entrada o solicita un nuevo enlace.');
            abort_if($r->has('id_cliente'), 403, 'La identidad se obtiene de la cuenta.');
            $d['id_cliente'] = $r->user()->idCliente();
            $d['origen'] = 'web';
        }
        abort_unless($d['id_cliente'] ?? null, 422, 'Indique id_cliente.');

        return response()->json(['datos' => (new CitaResource($agenda->reservar($r->user(), $d)))->resolve($r)], 201);
    }

    public function listar(Request $r)
    {
        $d = $r->validate([
            'fecha_desde' => 'nullable|date_format:Y-m-d',
            'fecha_hasta' => 'nullable|date_format:Y-m-d'.($r->filled('fecha_desde') ? '|after_or_equal:fecha_desde' : ''),
            'estado' => 'nullable|in:confirmada,completada,cancelada,no_asistio',
            'id_empleado' => 'nullable|integer',
            'id_cliente' => 'nullable|integer',
        ]);
        $u = $r->user();
        $q = Cita::with(AgendaService::RELACIONES_CITA);
        if ($u->es('cliente')) {
            $q->where('id_cliente', $u->idCliente());
        } elseif ($u->es('estilista') && ! $u->es('administracion', 'recepcion')) {
            $idEmp = $u->empleado?->id ?? 0;
            $q->whereHas('servicios', fn ($q) => $q->where('id_empleado', $idEmp));
        } else {
            abort_unless($u->es('administracion', 'recepcion'), 403);
        }

        if (isset($d['estado'])) {
            $q->where('estado', $d['estado']);
        }
        if (isset($d['id_cliente'])) {
            $q->where('id_cliente', $d['id_cliente']);
        }
        if (isset($d['id_empleado'])) {
            $q->whereHas('servicios', fn ($q) => $q->where('id_empleado', $d['id_empleado']));
        }
        if (isset($d['fecha_desde'])) {
            $q->whereDate('fecha', '>=', $d['fecha_desde']);
        }
        if (isset($d['fecha_hasta'])) {
            $q->whereDate('fecha', '<=', $d['fecha_hasta']);
        }

        $p = $q->orderBy('fecha')->orderBy('id')->paginate(30, ['*'], 'pagina');

        return [
            'datos' => CitaResource::collection($p->items())->resolve($r),
            'meta' => ['pagina' => $p->currentPage(), 'total' => $p->total(), 'ultima_pagina' => $p->lastPage()],
        ];
    }

    public function detalle(Request $r, int $id)
    {
        $c = Cita::with(AgendaService::RELACIONES_CITA)->findOrFail($id);
        Gate::authorize('view', $c);

        return ['datos' => (new CitaResource($c))->resolve($r)];
    }

    public function cambiar(Request $r, int $id, AgendaService $agenda)
    {
        $c = Cita::with('servicios')->findOrFail($id);
        $accion = $r->segment(5);
        Gate::authorize(match ($accion) {
            'reprogramar' => 'reprogramar',
            'completar', 'marcar-inasistencia' => 'completar',
            default => 'update',
        }, $c);

        $d = match ($accion) {
            'reprogramar' => $r->validate([
                'fecha' => 'required|date_format:Y-m-d|after_or_equal:today',
                'servicios' => 'sometimes|array|min:1|max:20',
                'servicios.*.id_servicio_cita' => 'required|integer|distinct',
                'servicios.*.id_empleado' => 'sometimes|integer|exists:empleados,id',
                'servicios.*.hora_inicio' => 'sometimes|date_format:H:i',
                'motivo' => 'nullable|string|max:2000',
            ]),
            'cancelar' => $r->validate([
                'motivo' => ($r->user()->es('cliente') ? 'nullable' : 'required').'|string|max:2000',
            ]),
            'completar' => $r->validate([
                'servicios' => 'required|array|min:1|max:20',
                'servicios.*.id_servicio_cita' => 'required|integer|distinct',
                'servicios.*.estado_servicio' => 'required|in:realizado,cancelado,no_realizado',
                'servicios.*.motivo_estado_servicio' => 'nullable|string|max:2000',
                'servicios.*.nota' => 'sometimes|nullable|array:descripcion_tratamiento,observaciones',
                'servicios.*.nota.descripcion_tratamiento' => 'nullable|string|max:5000',
                'servicios.*.nota.observaciones' => 'nullable|string|max:5000',
            ]),
            default => [],
        };

        return ['datos' => (new CitaResource($agenda->cambiar($r->user(), $id, $accion, $d)))->resolve($r)];
    }

    public function estadoServicio(Request $r, int $id, int $idServicioCita, AgendaService $agenda)
    {
        $d = $r->validate([
            'estado_servicio' => 'required|in:pendiente,en_proceso,realizado,cancelado,no_realizado',
            'motivo_estado_servicio' => 'nullable|string|max:2000',
        ]);

        return ['datos' => (new CitaResource($agenda->actualizarEstadoServicio($r->user(), $id, $idServicioCita, $d)))->resolve($r)];
    }

    public function guardarNotaServicio(Request $r, int $id, int $idServicioCita, AgendaService $agenda)
    {
        $d = $r->validate([
            'descripcion_tratamiento' => 'nullable|string|max:5000',
            'observaciones' => 'nullable|string|max:5000',
        ]);

        return ['datos' => (new CitaResource($agenda->guardarNotaServicio($r->user(), $id, $idServicioCita, $d)))->resolve($r)];
    }

    public function aplicarDescuentoManual(Request $r, int $id, int $idServicioCita, AgendaService $agenda)
    {
        $d = $r->validate([
            'monto' => 'required|numeric|decimal:0,2|gt:0|max:9999999999.99',
            'id_motivo_descuento' => 'nullable|integer|exists:motivos_descuento,id',
            'nota' => 'nullable|string|max:2000',
        ]);

        return ['datos' => (new CitaResource($agenda->aplicarDescuentoManual($r->user(), $id, $idServicioCita, $d)))->resolve($r)];
    }

    public function eliminarDescuentoManual(Request $r, int $id, int $idServicioCita, AgendaService $agenda)
    {
        return ['datos' => (new CitaResource($agenda->eliminarDescuentoManual($id, $idServicioCita)))->resolve($r)];
    }
}
