<?php

namespace Database\Seeders;

use App\Models\Aviso;
use App\Models\CategoriaInventario;
use App\Models\Cita;
use App\Models\Cliente;
use App\Models\ConfiguracionEstudio;
use App\Models\Empleado;
use App\Models\HistorialCita;
use App\Models\Insumo;
use App\Models\MetodoPago;
use App\Models\MotivoDescuento;
use App\Models\NivelFidelizacion;
use App\Models\Persona;
use App\Models\Rol;
use App\Models\Servicio;
use App\Models\TipoDocumento;
use App\Models\User;
use App\Modules\Agenda\AgendaService;
use App\Modules\Agenda\Disponibilidad;
use App\Modules\Caja\CajaService;
use App\Modules\Fidelizacion\FidelizacionService;
use App\Modules\Inventario\InventarioService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;

class DatosPruebaSeeder extends Seeder
{
    private array $accesos;

    private int $idTipoDni;

    private const CUENTAS_PREDETERMINADAS = [
        'admin' => ['correo' => 'admin@milibrows.test', 'contrasena' => 'MiliBrows2026', 'rol' => 'administracion', 'nombre' => 'Milagros Quispe Salazar'],
        'recepcionista' => ['correo' => 'recepcionista@milibrows.test', 'contrasena' => 'MiliBrows2026', 'rol' => 'recepcion', 'nombre' => 'Valeria Paredes Cruz'],
        'estilista_mariana' => ['correo' => 'mariana@milibrows.test', 'contrasena' => 'MiliBrows2026', 'rol' => 'estilista', 'nombre' => 'Mariana Torres'],
        'estilista_camila' => ['correo' => 'camila@milibrows.test', 'contrasena' => 'MiliBrows2026', 'rol' => 'estilista', 'nombre' => 'Camila Rojas'],
        'estilista_lucia' => ['correo' => 'lucia@milibrows.test', 'contrasena' => 'MiliBrows2026', 'rol' => 'estilista', 'nombre' => 'Lucía García'],
        'cliente_glow' => ['correo' => 'sara@milibrows.test', 'contrasena' => 'MiliBrows2026', 'rol' => 'cliente', 'nivel' => 'Glow', 'nombre' => 'Sara Paredes Lozano'],
        'cliente_golden' => ['correo' => 'teresa@milibrows.test', 'contrasena' => 'MiliBrows2026', 'rol' => 'cliente', 'nivel' => 'Golden', 'nombre' => 'Teresa Mendoza Vega'],
        'cliente_vip' => ['correo' => 'maria@milibrows.test', 'contrasena' => 'MiliBrows2026', 'rol' => 'cliente', 'nivel' => 'VIP', 'nombre' => 'María López Chávez'],
    ];

    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            throw new RuntimeException('Los datos DEMO solo se cargan en entornos local o testing.');
        }

        $archivo = storage_path('app/private/datos-prueba.json');
        $this->accesos = File::exists($archivo) ? json_decode(File::get($archivo), true, 512, JSON_THROW_ON_ERROR) : [];
        foreach (self::CUENTAS_PREDETERMINADAS as $cuenta => $defecto) {
            if (! isset($this->accesos[$cuenta])) {
                $this->accesos[$cuenta] = $defecto;
            }
        }
        File::ensureDirectoryExists(dirname($archivo));
        File::put($archivo, json_encode($this->accesos, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n", true);

        DB::transaction(function () {
            ConfiguracionEstudio::lockForUpdate()->findOrFail(1);
            $this->idTipoDni = TipoDocumento::where('codigo', 'DNI')->sole()->id;

            $admin = $this->cuenta('admin', 'Milagros', 'Quispe', 'Salazar', '70000101', '987650101');
            $recepcion = $this->cuenta('recepcionista', 'Valeria', 'Paredes', 'Cruz', '70000102', '987650102');
            $mariana = $this->cuenta('estilista_mariana', 'Mariana', 'Torres', null, '70000103', '987650103')->empleado;
            $camila = $this->cuenta('estilista_camila', 'Camila', 'Rojas', null, '70000104', '987650104')->empleado;
            $lucia = $this->cuenta('estilista_lucia', 'Lucía', 'García', null, '70000105', '987650105')->empleado;

            $sara = $this->cuenta('cliente_glow', 'Sara', 'Paredes', 'Lozano', '70000001', '987650001')->persona->cliente;
            $teresa = $this->cuenta('cliente_golden', 'Teresa', 'Mendoza', 'Vega', '70000002', '987650002')->persona->cliente;
            $maria = $this->cuenta('cliente_vip', 'María', 'López', 'Chávez', '70000003', '987650003')->persona->cliente;
            $claudia = $this->ficha('Claudia', 'Flores', '70000004');
            $this->ficha('Daniela', 'Vargas', '70000005');

            foreach (['Promoción del mes', 'Cortesía del estudio', 'Cumpleaños'] as $motivo) {
                MotivoDescuento::firstOrCreate(['nombre' => $motivo], ['activo' => true]);
            }

            $servicios = [];
            foreach ([
                ['perfilado', 'Perfilado de cejas', 35, 30, 'Diseño personalizado y depilación con pinza y cera suave.'],
                ['laminado', 'Laminado de cejas', 80, 60, 'Alisado y fijación semipermanente para cejas más pobladas y definidas.'],
                ['tinte', 'Tinte de cejas', 35, 30, 'Coloración natural adaptada a tu tono de piel y cabello.'],
                ['lifting', 'Lifting de pestañas', 100, 60, 'Curvatura natural desde la raíz con nutrición de keratina.'],
                ['extensiones', 'Extensiones clásicas', 150, 120, 'Aplicación pelo a pelo para una mirada definida y elegante.'],
                ['limpieza', 'Limpieza facial', 90, 60, 'Higiene profunda con exfoliación, extracción suave y mascarilla calmante.'],
                ['hidratacion', 'Hidratación facial', 60, 45, 'Tratamiento intensivo para devolver luminosidad y suavidad a la piel.'],
                ['depilacion', 'Depilación de bozo', 25, 20, 'Depilación delicada con cera hipoalergénica.'],
            ] as [$clave, $nombre, $precio, $duracion, $descripcion]) {
                $servicios[$clave] = Servicio::firstOrCreate(
                    ['nombre' => $nombre],
                    ['precio' => $precio, 'duracion_minutos' => $duracion, 'descripcion' => $descripcion, 'activo' => true]
                );
            }

            $this->habilitar($mariana, collect($servicios)->except(['limpieza', 'hidratacion'])->all());
            $this->habilitar($camila, $servicios);
            $this->habilitar($lucia, collect($servicios)->only(['perfilado', 'laminado', 'tinte', 'lifting', 'depilacion'])->all());

            $base = CarbonImmutable::today()->startOfWeek()->subWeek();
            $citaSara = $this->historica($sara, $lucia, [$servicios['perfilado']],
                $base->addDay()->setTime(12, 0), $recepcion, 'completada', ['realizado']);
            $citaTeresa1 = $this->historica($teresa, $mariana, [$servicios['perfilado'], $servicios['laminado'], $servicios['tinte']],
                $base->setTime(11, 0), $recepcion, 'completada', ['realizado', 'realizado', 'no_realizado']);
            $citaTeresa2 = $this->historica($teresa, $camila, [$servicios['lifting'], $servicios['extensiones']],
                $base->addDays(2)->setTime(11, 0), $recepcion, 'completada', ['realizado', 'realizado']);
            $citaMaria = $this->historica($maria, $camila, [$servicios['laminado'], $servicios['extensiones'], $servicios['limpieza']],
                $base->addDays(3)->setTime(10, 30), $recepcion, 'completada', ['realizado', 'realizado', 'realizado']);
            $this->historica($claudia, $mariana, [$servicios['perfilado'], $servicios['tinte']],
                $base->addDays(3)->setTime(15, 0), $recepcion, 'completada', ['realizado', 'realizado']);
            $this->historica($teresa, $mariana, [$servicios['laminado']],
                $base->addDays(4)->setTime(14, 0), $recepcion, 'cancelada');
            $this->historica($sara, $camila, [$servicios['limpieza']],
                $base->addDays(5)->setTime(16, 0), $recepcion, 'no_asistio');

            $this->cobros($recepcion, [$citaSara, $citaTeresa1, $citaTeresa2, $citaMaria]);
            $this->ajustarNivel($admin, $teresa, 350, 'Saldo inicial nivel Golden');
            $this->ajustarNivel($admin, $maria, 650, 'Saldo inicial nivel VIP');

            $this->futura($sara, $mariana, [$servicios['perfilado'], $servicios['tinte']], $recepcion);
            $this->futura($teresa, $camila, [$servicios['limpieza'], $servicios['hidratacion']], $recepcion);
            $this->futura($maria, $lucia, [$servicios['laminado'], $servicios['lifting']], $recepcion);
            $this->futura($claudia, $mariana, [$servicios['laminado']], $recepcion);

            $this->inventario($admin, $mariana, $camila, $lucia);
        }, 3);
        $this->command?->info('Datos de prueba cargados en '.DB::connection()->getDatabaseName().'. Credenciales: '.$archivo);
    }

    private function cuenta(string $clave, string $nombre, string $paterno, ?string $materno, string $dni, string $telefono = '900000000'): User
    {
        $datos = $this->accesos[$clave];
        if ($u = User::where('correo', $datos['correo'])->first()) {
            return $u->load(['persona.cliente', 'empleado', 'roles']);
        }
        if (Persona::where('id_tipo_documento', $this->idTipoDni)->where('numero_documento', $dni)->exists()) {
            throw new RuntimeException('El DNI '.$dni.' ya existe; no se vincularon datos ajenos.');
        }
        $persona = Persona::create([
            'id_tipo_documento' => $this->idTipoDni,
            'numero_documento' => $dni,
            'nombre' => $nombre,
            'apellido_paterno' => $paterno,
            'apellido_materno' => $materno,
            'telefono' => $telefono,
            'correo_contacto' => $datos['correo'],
        ]);
        $u = User::create([
            'id_persona' => $persona->id,
            'correo' => $datos['correo'],
            'contrasena' => $datos['contrasena'],
        ]);
        $u->roles()->attach(Rol::where('codigo', $datos['rol'])->sole()->id);
        if ($datos['rol'] === 'cliente') {
            Cliente::create(['id_persona' => $persona->id]);
        } else {
            Empleado::create(['id_usuario' => $u->id, 'admite_reservas' => $datos['rol'] === 'estilista']);
        }

        return $u->fresh(['persona.cliente', 'empleado', 'roles']);
    }

    private function ajustarNivel(User $admin, Cliente $cliente, int $puntosObjetivo, string $motivo): void
    {
        $fidelizacion = app(FidelizacionService::class);
        $actuales = $fidelizacion->saldo($cliente->id);
        if ($actuales < $puntosObjetivo) {
            $fidelizacion->ajustar($admin, [
                'id_cliente' => $cliente->id,
                'puntos' => $puntosObjetivo - $actuales,
                'motivo' => $motivo,
            ]);
        }
    }

    private function ficha(string $nombre, string $paterno, string $dni): Cliente
    {
        $p = Persona::where('id_tipo_documento', $this->idTipoDni)->where('numero_documento', $dni)->first();
        $p ??= Persona::create([
            'id_tipo_documento' => $this->idTipoDni,
            'numero_documento' => $dni,
            'nombre' => $nombre,
            'apellido_paterno' => $paterno,
            'telefono' => '900000000',
        ]);

        return Cliente::firstOrCreate(['id_persona' => $p->id]);
    }

    private function habilitar(Empleado $e, array $servicios): void
    {
        foreach (range(1, 6) as $dia) {
            $e->horarios()->firstOrCreate(
                ['dia_semana' => $dia, 'hora_inicio' => '10:00:00'],
                ['hora_fin' => '19:00:00']
            );
        }
        $e->servicios()->syncWithoutDetaching(collect($servicios)->pluck('id')->all());
    }

    private function historica(Cliente $cliente, Empleado $e, array $servicios, CarbonImmutable $inicio, User $autor, string $estado, array $resultados = []): Cita
    {
        if ($c = Cita::where('id_cliente', $cliente->id)->whereDate('fecha', $inicio->format('Y-m-d'))->first()) {
            return $c;
        }
        $tieneCuenta = $cliente->persona?->usuario !== null;
        $nivel = $tieneCuenta ? NivelFidelizacion::where('puntos_minimos', 0)->first() : null;
        $c = Cita::create([
            'id_cliente' => $cliente->id,
            'id_usuario_creador' => $autor->id,
            'id_nivel' => $nivel?->id,
            'fecha' => $inicio->format('Y-m-d'),
            'origen' => 'recepcion',
            'estado' => 'confirmada',
            'numero_revision' => 1,
            'fecha_creacion' => $inicio->subDay(),
        ]);
        $cursor = $inicio;
        foreach ($servicios as $s) {
            $lista = (float) $s->precio;
            $desc = round($lista * ((float) ($nivel?->porcentaje_descuento ?? 0) / 100), 2);
            $c->servicios()->create([
                'id_servicio' => $s->id,
                'id_empleado' => $e->id,
                'hora_inicio' => $cursor->format('H:i:s'),
                'duracion_minutos' => $s->duracion_minutos,
                'precio_lista' => number_format($lista, 2, '.', ''),
                'monto_descuento_automatico' => number_format($desc, 2, '.', ''),
                'estado_servicio' => 'pendiente',
            ]);
            $cursor = $cursor->addMinutes($s->duracion_minutos);
        }
        HistorialCita::create([
            'id_cita' => $c->id,
            'id_usuario_responsable' => $autor->id,
            'numero_revision' => 1,
            'tipo_cambio' => 'creacion',
            'detalle_cambios' => ['origen' => 'recepcion', 'estado' => 'confirmada'],
            'fecha_creacion' => $inicio->subDay(),
        ]);

        $accion = match ($estado) {
            'completada' => 'completar',
            'cancelada' => 'cancelar',
            default => 'marcar-inasistencia',
        };
        $datos = ['motivo' => 'Cancelación solicitada por la clienta vía recepción.'];
        if ($estado === 'completada') {
            $datos = [
                'servicios' => $c->servicios->map(fn ($s, $i) => [
                    'id_servicio_cita' => $s->id,
                    'estado_servicio' => $resultados[$i],
                    'motivo_estado_servicio' => $resultados[$i] === 'realizado' ? null : 'La clienta decidió omitir este servicio.',
                    'nota' => $resultados[$i] === 'realizado'
                        ? ['descripcion_tratamiento' => 'Atención realizada según protocolo del estudio.', 'observaciones' => 'Sin observaciones adicionales.']
                        : null,
                ])->all(),
            ];
        }
        $c = app(AgendaService::class)->cambiar($estado === 'completada' ? $e->usuario : $autor, $c->id, $accion, $datos);

        return $c->fresh();
    }

    private function futura(Cliente $cliente, Empleado $e, array $servicios, User $autor): void
    {
        if (Cita::where('id_cliente', $cliente->id)->where('estado', 'confirmada')->where('fecha', '>=', today())->exists()) {
            return;
        }
        $disponibilidad = app(Disponibilidad::class);
        $duracion = collect($servicios)->sum('duracion_minutos');
        for ($dia = 1; $dia <= 21; $dia++) {
            $fecha = CarbonImmutable::today()->addDays($dia);
            foreach ($disponibilidad->intervalos($e, $fecha, $duracion) as [$inicio, $fin]) {
                $inicio = $inicio->ceilMinutes(15);
                if ($inicio->addMinutes($duracion) > $fin) {
                    continue;
                }
                $lineas = [];
                $cursor = $inicio;
                foreach ($servicios as $s) {
                    $lineas[] = [
                        'id_servicio' => $s->id,
                        'id_empleado' => $e->id,
                        'hora_inicio' => $cursor->format('H:i'),
                    ];
                    $cursor = $cursor->addMinutes($s->duracion_minutos);
                }
                $c = app(AgendaService::class)->reservar($autor, [
                    'id_cliente' => $cliente->id,
                    'fecha' => $fecha->format('Y-m-d'),
                    'origen' => 'recepcion',
                    'servicios' => $lineas,
                ]);
                Aviso::where('id_cita', $c->id)->update(['estado' => 'descartada']);

                return;
            }
        }
        throw new RuntimeException('No hay horario disponible para una cita DEMO en los próximos 21 días.');
    }

    private function cobros(User $recepcion, array $citas): void
    {
        $caja = app(CajaService::class);
        $metodos = ['efectivo', 'yape', 'tarjeta'];
        foreach ($citas as $i => $c) {
            if ($c->cobros()->exists()) {
                continue;
            }
            $total = (float) $c->servicios()->with('descuentoManual')->where('estado_servicio', 'realizado')->get()->sum(fn ($s) => (float) $s->precio_final);
            $codigo = $metodos[$i % count($metodos)];
            $metodoId = MetodoPago::where('codigo', $codigo)->value('id')
                ?? MetodoPago::where('codigo', 'efectivo')->sole()->id;
            $caja->cobrar($recepcion, [
                'id_cita' => $c->id,
                'id_metodo_pago' => $metodoId,
                'importe' => number_format($total, 2, '.', ''),
                'referencia_pago' => $codigo === 'efectivo' ? null : 'OP-'.(104200 + $i),
            ]);
        }
    }

    private function inventario(User $admin, Empleado $e1, Empleado $e2, Empleado $e3): void
    {
        $categoria = CategoriaInventario::firstOrCreate(['nombre' => 'Material del estudio']);
        $s = app(InventarioService::class);
        $estilistas = [$e1, $e2, $e3];
        foreach ([['Guantes', 100, 20, 10], ['Cepillos de cejas', 30, 10, 5], ['Pigmento de cejas', 8, 3, 2], ['Adhesivo de pestañas', 4, 3, 1], ['Discos de algodón', 80, 20, 10]] as $i => [$nombre, $stock, $minimo, $cantidad]) {
            $insumo = Insumo::firstOrCreate(
                ['nombre' => $nombre],
                ['id_categoria' => $categoria->id, 'existencias_minimas' => $minimo, 'existencias_actuales' => 0, 'activo' => true]
            );
            if ($insumo->existencias_actuales === 0) {
                $s->mover($admin, [
                    'id_insumo' => $insumo->id,
                    'tipo_movimiento' => 'entrada',
                    'variacion_cantidad' => $stock,
                    'motivo' => 'Existencias iniciales',
                ]);
                $entrega = $s->entregar($admin, [
                    'id_empleado' => $estilistas[$i % count($estilistas)]->id,
                    'observacion' => 'Entrega inicial',
                    'items' => [['id_insumo' => $insumo->id, 'cantidad' => $cantidad]],
                ]);
                if ($i === 2) {
                    $s->agotar($admin, $entrega->asignaciones->first()->id_movimiento);
                }
            }
        }
    }
}
