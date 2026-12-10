<?php

namespace Database\Seeders;

use App\Models\Aviso;
use App\Models\CategoriaInventario;
use App\Models\CategoriaServicio;
use App\Models\Cita;
use App\Models\Cliente;
use App\Models\Empleado;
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
use App\Modules\Caja\CajaService;
use App\Modules\Inventario\InventarioService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * Datos de demostración con apariencia real para la presentación del viernes 11/12/2026 a las 19:00.
 *
 * Requisitos: base recién migrada (sin servicios ni citas) y una cuenta de Administración
 * creada antes con `php artisan milibrows:crear-admin`. El seeder no crea administradores.
 *
 * Cada evento (reserva, cierre, cobro, entrega de insumos) se ejecuta con el reloj simulado en
 * su fecha real, tanto en PHP como en MySQL (SET TIMESTAMP), para que el historial, los cobros
 * y los puntos queden coherentes. El estado final corresponde al 11/12/2026 a las 18:45.
 */
class DatosPruebaSeeder extends Seeder
{
    private const AHORA_FINAL = '2026-12-11 18:45:00';

    private const CUENTAS_PREDETERMINADAS = [
        'recepcionista' => ['correo' => 'recepcionista@milibrows.test', 'contrasena' => 'MiliBrows2026', 'rol' => 'recepcion', 'nombre' => 'Valeria Paredes Cruz'],
        'estilista_mariana' => ['correo' => 'mariana@milibrows.test', 'contrasena' => 'MiliBrows2026', 'rol' => 'estilista', 'nombre' => 'Mariana Torres'],
        'estilista_camila' => ['correo' => 'camila@milibrows.test', 'contrasena' => 'MiliBrows2026', 'rol' => 'estilista', 'nombre' => 'Camila Rojas'],
        'estilista_lucia' => ['correo' => 'lucia@milibrows.test', 'contrasena' => 'MiliBrows2026', 'rol' => 'estilista', 'nombre' => 'Lucía García'],
        'cliente_glow' => ['correo' => 'sara@milibrows.test', 'contrasena' => 'MiliBrows2026', 'rol' => 'cliente', 'nivel' => 'Glow', 'nombre' => 'Sara Paredes Lozano'],
        'cliente_golden' => ['correo' => 'teresa@milibrows.test', 'contrasena' => 'MiliBrows2026', 'rol' => 'cliente', 'nivel' => 'Golden', 'nombre' => 'Teresa Mendoza Vega'],
        'cliente_vip' => ['correo' => 'maria@milibrows.test', 'contrasena' => 'MiliBrows2026', 'rol' => 'cliente', 'nivel' => 'VIP', 'nombre' => 'María López Chávez'],
    ];

    private array $accesos;

    private int $idTipoDni;

    private User $admin;

    private User $recepcion;

    /** @var array<string, Empleado> */
    private array $estilistas = [];

    /** @var array<string, Cliente> */
    private array $clientes = [];

    /** @var array<string, Servicio> */
    private array $servicios = [];

    /** @var array<string, Insumo> */
    private array $insumos = [];

    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            throw new RuntimeException('Los datos DEMO solo se cargan en entornos local o testing.');
        }

        $admin = User::where('activo', true)
            ->whereHas('roles', fn ($q) => $q->where('codigo', 'administracion'))
            ->orderBy('id')
            ->first();
        if (! $admin) {
            throw new RuntimeException('Primero crea la cuenta de Administración con: php artisan milibrows:crear-admin <correo> <dni> <nombre> <apellido_paterno> [apellido_materno]');
        }
        if (Servicio::exists() || Cita::exists()) {
            throw new RuntimeException('La base ya tiene servicios o citas. Ejecuta php artisan migrate:fresh, crea el administrador y vuelve a cargar los datos.');
        }
        $this->admin = $admin;

        $archivo = storage_path('app/private/datos-prueba.json');
        $guardados = File::exists($archivo) ? json_decode(File::get($archivo), true, 512, JSON_THROW_ON_ERROR) : [];
        $this->accesos = [];
        foreach (self::CUENTAS_PREDETERMINADAS as $cuenta => $defecto) {
            $this->accesos[$cuenta] = $guardados[$cuenta] ?? $defecto;
        }
        File::ensureDirectoryExists(dirname($archivo));
        File::put($archivo, json_encode($this->accesos, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n", true);

        try {
            DB::transaction(function () {
                $this->en('2026-10-26 09:00', function () {
                    $this->idTipoDni = TipoDocumento::where('codigo', 'DNI')->sole()->id;
                    $this->nivelesFidelizacion();
                    $this->personal();
                    $this->catalogo();
                    $this->habilitarEstilistas();
                    foreach (['Promoción del mes', 'Cortesía del estudio', 'Cumpleaños'] as $motivo) {
                        MotivoDescuento::firstOrCreate(['nombre' => $motivo], ['activo' => true]);
                    }
                });
                $this->en('2026-10-27 10:00', fn () => $this->clientesIniciales());
                $this->inventario();
                $this->historial();
                $this->agendaPresentacion();

                // Ningún aviso de datos DEMO debe enviarse (correos ficticios @milibrows.test).
                $this->en(self::AHORA_FINAL, fn () => Aviso::where('estado', 'pendiente')->update(['estado' => 'descartada']));
            });
        } finally {
            Carbon::setTestNow();
            CarbonImmutable::setTestNow();
            DB::unprepared('SET TIMESTAMP = DEFAULT');
        }

        $this->command?->info('Datos de prueba cargados en '.DB::connection()->getDatabaseName().'. Credenciales: '.$archivo);
    }

    /** Ejecuta $fn con el reloj de PHP y de MySQL detenidos en $momento (America/Lima). */
    private function en(string|CarbonImmutable $momento, callable $fn): mixed
    {
        $m = $momento instanceof CarbonImmutable ? $momento : CarbonImmutable::parse($momento);
        Carbon::setTestNow($m);
        CarbonImmutable::setTestNow($m);
        DB::unprepared('SET TIMESTAMP = '.$m->getTimestamp());

        return $fn();
    }

    /** Niveles del estudio: 1 punto por cada S/ 1 pagado. Glow se obtiene al crear la cuenta. */
    private function nivelesFidelizacion(): void
    {
        foreach ([['Glow', 0, '4.00'], ['Golden', 600, '8.00'], ['VIP', 1000, '12.00']] as [$nombre, $puntos, $descuento]) {
            NivelFidelizacion::updateOrCreate(
                ['nombre' => $nombre],
                ['puntos_minimos' => $puntos, 'porcentaje_descuento' => $descuento, 'activo' => true]
            );
        }
    }

    // ------------------------------------------------------------------ personas

    private function personal(): void
    {
        $this->recepcion = $this->cuenta('recepcionista', 'Valeria', 'Paredes', 'Cruz', '45871236', '987 650 102');
        $this->estilistas['mariana'] = $this->cuenta('estilista_mariana', 'Mariana', 'Torres', 'Huamán', '46120589', '987 650 103')->empleado;
        $this->estilistas['camila'] = $this->cuenta('estilista_camila', 'Camila', 'Rojas', 'Delgado', '47309854', '987 650 104')->empleado;
        $this->estilistas['lucia'] = $this->cuenta('estilista_lucia', 'Lucía', 'García', 'Ramírez', '48250317', '987 650 105')->empleado;
    }

    private function clientesIniciales(): void
    {
        $this->clientes['sara'] = $this->cuenta('cliente_glow', 'Sara', 'Paredes', 'Lozano', '72451896', '991 234 501')->persona->cliente;
        $this->clientes['teresa'] = $this->cuenta('cliente_golden', 'Teresa', 'Mendoza', 'Vega', '70983214', '991 234 502')->persona->cliente;
        $this->clientes['maria'] = $this->cuenta('cliente_vip', 'María', 'López', 'Chávez', '71638047', '991 234 503')->persona->cliente;

        foreach ([
            'claudia' => ['Claudia', 'Flores', 'Medina', '73520964', '994 118 230', 'claudia.flores@gmail.com'],
            'daniela' => ['Daniela', 'Vargas', 'Ríos', '74189632', '995 402 117', null],
            'andrea' => ['Andrea', 'Castillo', 'Ramos', '72960485', '996 581 042', 'andrea.castillo.r@hotmail.com'],
            'fiorella' => ['Fiorella', 'Huamán', 'Díaz', '75034128', '997 263 815', null],
            'rosa' => ['Rosa', 'Quispe', 'Mamani', '41827563', '998 340 621', null],
            'valentina' => ['Valentina', 'Ríos', 'Soto', '76215049', '999 712 436', 'valentina.rios.soto@gmail.com'],
            'lucero' => ['Lucero', 'Chávez', 'Silva', '73891520', '992 507 384', null],
        ] as $clave => [$nombre, $paterno, $materno, $dni, $telefono, $correo]) {
            $persona = Persona::create([
                'id_tipo_documento' => $this->idTipoDni,
                'numero_documento' => $dni,
                'nombre' => $nombre,
                'apellido_paterno' => $paterno,
                'apellido_materno' => $materno,
                'telefono' => $telefono,
                'correo_contacto' => $correo,
            ]);
            $this->clientes[$clave] = Cliente::create(['id_persona' => $persona->id]);
        }
    }

    private function cuenta(string $clave, string $nombre, string $paterno, ?string $materno, string $dni, string $telefono): User
    {
        $datos = $this->accesos[$clave];
        if (User::where('correo', $datos['correo'])->exists()) {
            throw new RuntimeException('La cuenta '.$datos['correo'].' ya existe; ejecuta migrate:fresh antes de cargar los datos.');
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
        // Los correos @milibrows.test no reciben mensajes: las cuentas de prueba nacen verificadas.
        $u->markEmailAsVerified();
        $u->roles()->attach(Rol::where('codigo', $datos['rol'])->sole()->id);
        if ($datos['rol'] === 'cliente') {
            Cliente::create(['id_persona' => $persona->id]);
        } else {
            Empleado::create(['id_usuario' => $u->id, 'admite_reservas' => $datos['rol'] === 'estilista']);
        }

        return $u->fresh(['persona.cliente', 'empleado', 'roles']);
    }

    // ------------------------------------------------------------------ catálogo

    private function catalogo(): void
    {
        $categorias = [];
        foreach ([['cejas', 'Cejas', 1], ['labios', 'Labios', 2], ['pestanas', 'Pestañas', 3], ['unas', 'Uñas', 4], ['cabello', 'Cabello', 5]] as [$clave, $nombre, $orden]) {
            $categorias[$clave] = CategoriaServicio::firstOrCreate(['nombre' => $nombre], ['orden' => $orden]);
        }

        foreach ([
            ['microblading', 'cejas', 'Microblading', 250, 120,
                "Técnica semipermanente que recrea el vello de la ceja con trazos pelo a pelo, para un resultado natural y definido. Comenzamos con una evaluación previa y un diseño de visagismo según la estructura de tu rostro; luego aplicamos anestesia tópica y realizamos los trazos con inductor manual y pigmentos de alta calidad. Al finalizar te damos las indicaciones de cuidado posterior.\n\nDuración del efecto: hasta 12 meses.\nRetoque recomendado a los 30 días: S/ 120."],
            ['powder', 'cejas', 'Powder Brows', 280, 150,
                "Sombreado degradado con dermógrafo que simula un maquillaje suave y uniforme. Ideal para pieles mixtas o grasas. Incluye evaluación de piel, diseño geométrico personalizado y anestesia tópica.\n\nDuración del efecto: hasta 18 meses.\nRetoque recomendado a los 30 días: S/ 120."],
            ['combo', 'cejas', 'Combo Brows', 300, 150,
                "Combina trazos pelo a pelo al inicio de la ceja con sombreado degradado en el cuerpo y la cola, para lograr mayor definición y densidad. Incluye diseño personalizado y anestesia tópica.\n\nDuración del efecto: hasta 18 meses.\nRetoque recomendado a los 30 días: S/ 140."],
            ['laminado', 'cejas', 'Laminado de cejas', 65, 50,
                "Reestructura la dirección del vello natural para lograr cejas más pobladas, ordenadas y definidas. Incluye limpieza profunda, alisado y fijación suave, perfilado e hidratación con keratina. Tinte opcional.\n\nDuración del efecto: aproximadamente 5 semanas."],
            ['diseno', 'cejas', 'Diseño y depilación de cejas', 25, 35,
                "Diseño a medida a partir de la medición de simetría facial (visagismo). Incluye depilación con cera suave o pinza, recorte de vellos largos y pigmento temporal (henna o tinte) para mayor definición.\n\nDuración del efecto: aproximadamente 3 semanas. El tinte en piel dura unos 8 días."],
            ['labios', 'labios', 'Micropigmentación de labios', 300, 150,
                "Técnica acuarela o full lips que aporta un color saludable y un efecto de volumen natural. Incluye evaluación del tono natural, diseño de contorno para corregir asimetrías, anestesia tópica e implantación suave del pigmento.\n\nDuración del efecto: hasta 18 meses.\nRequiere retoque a los 30 días: S/ 140."],
            ['neutralizacion', 'labios', 'Neutralización de labios', 330, 180,
                "Tratamiento especializado para aclarar y emparejar labios oscuros, violáceos o con tono desigual, mediante pigmentos neutralizadores aplicados antes del tono final.\n\nDuración del efecto: hasta 18 meses.\nPrecio por sesión."],
            ['extensiones', 'pestanas', 'Extensiones de pestañas', 80, 120,
                "Disponibles en estilo clásico, volumen o efecto mojado (wispy). Incluye evaluación de la forma del ojo y de la salud de la pestaña natural, limpieza previa, parches hidratantes y aplicación pelo a pelo o en abanicos ligeros con adhesivos profesionales.\n\nDuración del efecto: aproximadamente 4 semanas.\nMantenimiento recomendado cada 18 días: S/ 50."],
            ['lifting', 'pestanas', 'Lifting de pestañas', 55, 60,
                "Eleva y curva tu pestaña natural desde la raíz para un efecto rímel sin extensiones. Incluye limpieza de párpados, moldes de silicona, loción nutritiva y tinte negro.\n\nDuración del efecto: aproximadamente 6 semanas."],
            ['manicura', 'unas', 'Manicura en gel', 35, 50,
                "Incluye limado y moldeado de uñas, limpieza de cutícula, exfoliación suave, esmaltado en gel con curado en lámpara LED e hidratación final.\n\nDuración del efecto: aproximadamente 3 semanas."],
            ['sistemas', 'unas', 'Sistemas de uñas', 75, 120,
                "Extensión o refuerzo de la uña natural con soft gel, acrílico o polygel, a tu elección. Incluye preparación de la uña, limado estructural y esmaltado en gel con acabado brillante o mate.\n\nDuración del efecto: aproximadamente 4 semanas. Requiere mantenimiento."],
            ['laceado', 'cabello', 'Laceado capilar', 130, 180,
                "Alisado orgánico, brasilero o dual según el diagnóstico de tu cabello. Incluye lavado purificante, aplicación del producto alisador, sellado térmico con plancha profesional y lavado final hidratante.\n\nDuración del efecto: hasta 4 meses, con uso de shampoo sin sal."],
            ['nutricion', 'cabello', 'Nutrición capilar', 60, 75,
                "Repara las puntas, devuelve el brillo y controla el frizz. Según lo que necesite tu cabello, aplicamos mascarillas, ampollas de hidratación profunda o botox capilar. Incluye lavado y cepillado final.\n\nDuración del efecto: aproximadamente 4 semanas."],
        ] as [$clave, $categoria, $nombre, $precio, $duracion, $descripcion]) {
            $this->servicios[$clave] = Servicio::create([
                'id_categoria' => $categorias[$categoria]->id,
                'nombre' => $nombre,
                'precio' => $precio,
                'duracion_minutos' => $duracion,
                'descripcion' => $descripcion,
                'activo' => true,
            ]);
        }
    }

    private function habilitarEstilistas(): void
    {
        $asignacion = [
            'mariana' => ['microblading', 'powder', 'combo', 'laminado', 'diseno', 'labios', 'neutralizacion'],
            'camila' => ['laminado', 'diseno', 'extensiones', 'lifting'],
            'lucia' => ['manicura', 'sistemas', 'laceado', 'nutricion'],
        ];
        foreach ($asignacion as $clave => $servicios) {
            $e = $this->estilistas[$clave];
            foreach (range(1, 6) as $dia) {
                $e->horarios()->create(['dia_semana' => $dia, 'hora_inicio' => '10:00:00', 'hora_fin' => '19:00:00']);
            }
            $e->servicios()->sync(collect($servicios)->map(fn ($s) => $this->servicios[$s]->id)->all());
        }
    }

    // ------------------------------------------------------------------ citas

    /** Atenciones pasadas: del 3/11 al 10/12, con cierres, cobros, una cancelación y una inasistencia. */
    private function historial(): void
    {
        $this->atencion('maria', 'mariana', '2026-11-03 10:00', ['microblading'], ['pago' => 'tarjeta', 'reservada' => '2026-10-28 18:20']);
        $this->atencion('claudia', 'lucia', '2026-11-04 15:00', ['manicura'], ['pago' => 'efectivo']);
        $this->atencion('teresa', 'camila', '2026-11-05 11:00', ['laminado', 'diseno'], ['pago' => 'yape', 'web' => true]);
        $this->atencion('maria', 'mariana', '2026-11-06 10:00', ['neutralizacion'], ['pago' => 'tarjeta']);
        $this->atencion('fiorella', 'lucia', '2026-11-06 16:00', ['laceado'], ['pago' => 'tarjeta']);
        $this->atencion('daniela', 'camila', '2026-11-07 10:00', ['extensiones'], ['pago' => 'plin']);
        $this->atencion('rosa', 'mariana', '2026-11-10 12:00', ['powder'], ['pago' => 'transferencia']);
        $this->atencion('maria', 'camila', '2026-11-12 17:00', ['extensiones'], ['pago' => 'yape', 'web' => true]);
        $this->atencion('teresa', 'mariana', '2026-11-13 10:00', ['combo'], ['pago' => 'tarjeta']);
        $this->atencion('andrea', 'mariana', '2026-11-14 10:00', ['combo'], ['pago' => 'tarjeta']);
        $this->atencion('lucero', 'lucia', '2026-11-14 11:00', ['sistemas'], ['pago' => 'efectivo']);
        $this->atencion('sara', 'lucia', '2026-11-17 15:00', ['manicura'], ['pago' => 'yape', 'web' => true]);
        $this->atencion('teresa', 'camila', '2026-11-19 11:00', ['lifting'], ['pago' => 'efectivo']);
        $this->atencion('valentina', 'mariana', '2026-11-21 10:00', ['labios'], ['pago' => 'tarjeta']);
        $this->atencion('claudia', 'camila', '2026-11-21 14:00', ['lifting', 'diseno'], [
            'pago' => 'efectivo',
            'no_realizados' => [1 => 'La clienta prefirió dejar el diseño de cejas para su próxima visita.'],
        ]);
        $this->atencion('teresa', 'lucia', '2026-11-24 10:00', ['laceado'], ['pago' => 'yape', 'web' => true]);
        $this->atencion('sara', 'camila', '2026-11-24 16:00', ['lifting'], ['resultado' => 'no_asistio', 'web' => true]);
        $this->atencion('maria', 'mariana', '2026-11-26 10:00', ['labios'], ['pago' => 'transferencia']);
        $this->atencion('rosa', 'lucia', '2026-11-28 11:00', ['laceado'], [
            'resultado' => 'cancelada',
            'motivo' => 'La clienta avisó por WhatsApp que estará de viaje; reprogramará más adelante.',
        ]);
        $this->atencion('daniela', 'camila', '2026-11-28 15:00', ['lifting'], ['pago' => 'yape']);
        $this->atencion('fiorella', 'mariana', '2026-12-01 11:00', ['laminado'], ['pago' => 'plin']);
        $this->atencion('maria', 'camila', '2026-12-02 11:00', ['lifting'], ['pago' => 'efectivo', 'web' => true]);
        $this->atencion('teresa', 'lucia', '2026-12-03 16:00', ['nutricion'], ['pago' => 'tarjeta', 'web' => true]);
        $this->atencion('andrea', 'lucia', '2026-12-05 10:00', ['manicura'], ['pago' => 'efectivo']);
        $this->atencion('lucero', 'mariana', '2026-12-05 12:00', ['neutralizacion'], ['pago' => 'tarjeta']);
        $this->atencion('valentina', 'camila', '2026-12-09 17:00', ['laminado', 'diseno'], ['pago' => 'yape']);
        $this->atencion('maria', 'lucia', '2026-12-10 15:00', ['nutricion'], ['pago' => 'yape', 'web' => true]);
    }

    /** Viernes 11/12 (día de la presentación), sábado 12/12 y semana siguiente. */
    private function agendaPresentacion(): void
    {
        // Viernes 11: dos atenciones cerradas y cobradas; la de las 17:30 queda pendiente para cerrarla en vivo.
        $this->atencion('daniela', 'mariana', '2026-12-11 10:00', ['microblading'], ['pago' => 'yape', 'reservada' => '2026-12-04 12:10']);
        $this->atencion('andrea', 'lucia', '2026-12-11 14:00', ['laceado'], ['pago' => 'tarjeta', 'reservada' => '2026-12-07 17:40']);
        $this->atencion('sara', 'camila', '2026-12-11 17:30', ['lifting'], ['resultado' => 'pendiente', 'web' => true, 'reservada' => '2026-12-08 21:15']);

        // Sábado 12: día lleno.
        $this->atencion('maria', 'camila', '2026-12-12 10:00', ['extensiones'], ['resultado' => 'pendiente', 'web' => true, 'reservada' => '2026-12-10 20:05']);
        $this->atencion('teresa', 'mariana', '2026-12-12 10:30', ['powder'], ['resultado' => 'pendiente', 'reservada' => '2026-12-05 11:30']);
        $this->atencion('claudia', 'lucia', '2026-12-12 11:00', ['sistemas'], ['resultado' => 'pendiente', 'reservada' => '2026-12-09 16:45']);
        $this->atencion('valentina', 'mariana', '2026-12-12 14:00', ['labios'], ['resultado' => 'pendiente', 'reservada' => '2026-12-10 10:20']);
        $this->atencion('fiorella', 'camila', '2026-12-12 14:30', ['laminado', 'diseno'], ['resultado' => 'pendiente', 'reservada' => '2026-12-10 15:00']);
        $this->atencion('rosa', 'lucia', '2026-12-12 15:00', ['nutricion'], ['resultado' => 'pendiente', 'reservada' => '2026-12-11 11:35']);
        $this->atencion('lucero', 'mariana', '2026-12-12 17:00', ['diseno'], ['resultado' => 'pendiente', 'reservada' => '2026-12-11 16:50']);

        // Semana siguiente.
        $this->atencion('daniela', 'camila', '2026-12-14 11:00', ['laminado'], ['resultado' => 'pendiente', 'reservada' => '2026-12-09 12:00']);
        $this->atencion('maria', 'lucia', '2026-12-15 16:00', ['manicura'], ['resultado' => 'pendiente', 'web' => true, 'reservada' => '2026-12-10 22:10']);
        $this->atencion('valentina', 'camila', '2026-12-17 15:00', ['lifting'], ['resultado' => 'pendiente', 'reservada' => '2026-12-11 10:45']);
        $this->atencion('andrea', 'lucia', '2026-12-19 11:00', ['nutricion'], ['resultado' => 'pendiente', 'reservada' => '2026-12-11 15:20']);
    }

    /**
     * Crea una cita con la lógica real de reservas y la lleva a su estado final.
     *
     * Opciones: resultado (completada | cancelada | no_asistio | pendiente), pago (código de método),
     * web (la reserva la hace la clienta desde el portal), reservada (fecha y hora de la reserva),
     * no_realizados ([índice => motivo]), motivo (de cancelación).
     */
    private function atencion(string $cliente, string $estilista, string $inicio, array $servicios, array $o = []): Cita
    {
        $inicio = CarbonImmutable::parse($inicio);
        $resultado = $o['resultado'] ?? 'completada';
        $e = $this->estilistas[$estilista];
        $c = $this->clientes[$cliente];
        $autor = ($o['web'] ?? false) ? $c->persona->usuario : $this->recepcion;
        $reservada = isset($o['reservada'])
            ? CarbonImmutable::parse($o['reservada'])
            : $inicio->subDays(3)->setTime(11, 15);
        if ($reservada->isSunday()) {
            $reservada = $reservada->subDay();
        }

        $lineas = [];
        $cursor = $inicio;
        foreach ($servicios as $clave) {
            $s = $this->servicios[$clave];
            $lineas[] = ['id_servicio' => $s->id, 'id_empleado' => $e->id, 'hora_inicio' => $cursor->format('H:i')];
            $cursor = $cursor->addMinutes($s->duracion_minutos);
        }
        $fin = $cursor;

        $agenda = app(AgendaService::class);
        $cita = $this->en($reservada, fn () => $agenda->reservar($autor, [
            'id_cliente' => $c->id,
            'fecha' => $inicio->format('Y-m-d'),
            'origen' => 'recepcion',
            'servicios' => $lineas,
        ]));

        if ($resultado === 'cancelada') {
            return $this->en($inicio->subDay()->setTime(17, 20), fn () => $agenda->cambiar($this->recepcion, $cita->id, 'cancelar', ['motivo' => $o['motivo']]));
        }
        if ($resultado === 'no_asistio') {
            return $this->en($inicio->addMinutes(30), fn () => $agenda->cambiar($this->recepcion, $cita->id, 'marcar-inasistencia', []));
        }
        if ($resultado === 'pendiente') {
            return $cita;
        }

        $noRealizados = $o['no_realizados'] ?? [];
        $cita = $this->en($fin, fn () => $agenda->cambiar($e->usuario, $cita->id, 'completar', [
            'servicios' => $cita->servicios->sortBy('hora_inicio')->values()->map(fn ($sc, $i) => [
                'id_servicio_cita' => $sc->id,
                'estado_servicio' => isset($noRealizados[$i]) ? 'no_realizado' : 'realizado',
                'motivo_estado_servicio' => $noRealizados[$i] ?? null,
                'nota' => isset($noRealizados[$i]) ? null : $this->nota($servicios[$i]),
            ])->all(),
        ]));

        if (isset($o['pago'])) {
            $this->en($fin->addMinutes(8), function () use ($cita, $o) {
                $total = (float) $cita->servicios()->with('descuentoManual')->where('estado_servicio', 'realizado')->get()
                    ->sum(fn ($s) => (float) $s->precio_final);
                app(CajaService::class)->cobrar($this->recepcion, [
                    'id_cita' => $cita->id,
                    'id_metodo_pago' => MetodoPago::where('codigo', $o['pago'])->sole()->id,
                    'importe' => number_format($total, 2, '.', ''),
                    'referencia_pago' => $o['pago'] === 'efectivo' ? null : 'OP-'.(482100 + $cita->id),
                ]);
            });
        }

        return $cita->fresh();
    }

    private function nota(string $servicio): array
    {
        return match ($servicio) {
            'microblading', 'powder', 'combo' => [
                'descripcion_tratamiento' => 'Diseño por visagismo aprobado por la clienta. Anestesia tópica 20 min. Pigmento castaño medio en dos pasadas.',
                'observaciones' => 'Buena retención del pigmento. Se entregan indicaciones de cuidado; agendar retoque en 30 días.',
            ],
            'labios', 'neutralizacion' => [
                'descripcion_tratamiento' => 'Corrección de contorno y aplicación de pigmento en técnica acuarela. Anestesia tópica previa.',
                'observaciones' => 'Leve inflamación esperada 24-48 h. Evitar alimentos muy calientes o picantes. Retoque a los 30 días.',
            ],
            'laminado', 'diseno' => [
                'descripcion_tratamiento' => 'Medición de simetría, diseño con hilo y depilación con cera suave. Fijación y nutrición con keratina.',
                'observaciones' => 'Vello sano. No mojar las cejas durante 24 horas.',
            ],
            'extensiones' => [
                'descripcion_tratamiento' => 'Volumen ligero, curva C, largos de 9 a 12 mm. Parches hidratantes y adhesivo de secado rápido.',
                'observaciones' => 'Pestaña natural en buen estado. Mantenimiento sugerido en 18 días.',
            ],
            'lifting' => [
                'descripcion_tratamiento' => 'Molde de silicona talla M, loción elevadora 8 min, fijador 6 min y tinte negro.',
                'observaciones' => 'Buena curvatura. Evitar vapor y rímel durante 24 horas.',
            ],
            'manicura', 'sistemas' => [
                'descripcion_tratamiento' => 'Preparación de cutícula, esmaltado en gel y curado en lámpara LED.',
                'observaciones' => 'Uñas en buen estado. Próximo mantenimiento en 3 semanas.',
            ],
            default => [
                'descripcion_tratamiento' => 'Diagnóstico capilar, lavado purificante, aplicación del tratamiento y sellado térmico.',
                'observaciones' => 'Usar shampoo sin sal. Próxima hidratación sugerida en 4 semanas.',
            ],
        };
    }

    // ------------------------------------------------------------------ inventario

    private function inventario(): void
    {
        $this->en('2026-10-30 10:00', function () {
            $categorias = [];
            foreach (['Micropigmentación', 'Pestañas', 'Uñas', 'Cabello'] as $nombre) {
                $categorias[$nombre] = CategoriaInventario::firstOrCreate(['nombre' => $nombre]);
            }
            $categorias['Insumos generales'] = CategoriaInventario::firstOrCreate(['nombre' => 'Insumos generales']);

            $inventario = app(InventarioService::class);
            foreach ([
                ['pigmento_cejas', 'Pigmento para cejas (frasco 10 ml)', 'Micropigmentación', 12, 4],
                ['agujas', 'Agujas de microblading (caja x 50)', 'Micropigmentación', 10, 3],
                ['anestesia', 'Anestesia tópica (tubo)', 'Micropigmentación', 6, 2],
                ['pigmento_labios', 'Pigmento para labios (frasco 10 ml)', 'Micropigmentación', 5, 2],
                ['adhesivo', 'Adhesivo para pestañas (5 ml)', 'Pestañas', 4, 2],
                ['bandejas', 'Pestañas en abanico (bandeja)', 'Pestañas', 15, 5],
                ['esmalte', 'Esmalte en gel (frasco)', 'Uñas', 24, 8],
                ['polygel', 'Polygel (tubo 30 g)', 'Uñas', 6, 2],
                ['keratina', 'Keratina alisadora (1 L)', 'Cabello', 3, 1],
                ['ampollas', 'Ampollas de hidratación', 'Cabello', 20, 6],
                ['guantes', 'Guantes de nitrilo (caja x 100)', 'Insumos generales', 20, 5],
                ['algodon', 'Discos de algodón (paquete)', 'Insumos generales', 30, 10],
            ] as [$clave, $nombre, $categoria, $stock, $minimo]) {
                $this->insumos[$clave] = Insumo::create([
                    'id_categoria' => $categorias[$categoria]->id,
                    'nombre' => $nombre,
                    'existencias_minimas' => $minimo,
                    'existencias_actuales' => 0,
                    'activo' => true,
                ]);
                $inventario->mover($this->admin, [
                    'id_insumo' => $this->insumos[$clave]->id,
                    'tipo_movimiento' => 'entrada',
                    'variacion_cantidad' => $stock,
                    'motivo' => 'Compra inicial a proveedor',
                ]);
            }
        });

        $entregas = [
            'mariana' => [['pigmento_cejas', 3], ['agujas', 2], ['anestesia', 2], ['pigmento_labios', 2], ['guantes', 2]],
            'camila' => [['adhesivo', 2], ['bandejas', 5], ['guantes', 2], ['algodon', 4]],
            'lucia' => [['esmalte', 6], ['polygel', 2], ['keratina', 1], ['ampollas', 5], ['guantes', 2]],
        ];
        $asignacionKeratina = null;
        $this->en('2026-11-02 09:30', function () use ($entregas, &$asignacionKeratina) {
            foreach ($entregas as $estilista => $items) {
                $entrega = app(InventarioService::class)->entregar($this->admin, [
                    'id_empleado' => $this->estilistas[$estilista]->id,
                    'observacion' => 'Entrega de inicio de mes',
                    'items' => collect($items)->map(fn ($i) => ['id_insumo' => $this->insumos[$i[0]]->id, 'cantidad' => $i[1]])->all(),
                ]);
                if ($estilista === 'lucia') {
                    $asignacionKeratina = $entrega->asignaciones
                        ->first(fn ($a) => $a->movimientoSalida->id_insumo === $this->insumos['keratina']->id);
                }
            }
        });

        // La keratina de Lucía se agota y se repone; el stock queda en el mínimo (alerta de reposición).
        if (! $asignacionKeratina) {
            throw new RuntimeException('No se encontró la entrega de keratina a Lucía.');
        }
        $this->en('2026-11-27 18:40', fn () => app(InventarioService::class)->agotar($this->admin, $asignacionKeratina->id_movimiento));
        $this->en('2026-11-28 09:15', fn () => app(InventarioService::class)->entregar($this->admin, [
            'id_empleado' => $this->estilistas['lucia']->id,
            'observacion' => 'Reposición de keratina agotada',
            'items' => [['id_insumo' => $this->insumos['keratina']->id, 'cantidad' => 1]],
        ]));
        $this->en('2026-12-07 10:00', fn () => app(InventarioService::class)->entregar($this->admin, [
            'id_empleado' => $this->estilistas['camila']->id,
            'observacion' => 'Reposición para la semana',
            'items' => [['id_insumo' => $this->insumos['bandejas']->id, 'cantidad' => 4], ['id_insumo' => $this->insumos['algodon']->id, 'cantidad' => 6]],
        ]));
    }
}
