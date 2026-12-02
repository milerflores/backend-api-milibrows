<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // ===================== PERSONAS Y ACCESO =====================
        Schema::create('tipos_documento', function (Blueprint $t) {
            $t->id();
            $t->string('codigo', 20)->unique();
            $t->string('nombre', 100);
            $t->boolean('activo')->default(true);
        });

        Schema::create('personas', function (Blueprint $t) {
            $t->id();
            $t->foreignId('id_tipo_documento')->constrained('tipos_documento');
            $t->string('numero_documento', 20);
            $t->string('nombre', 100);
            $t->string('apellido_paterno', 100);
            $t->string('apellido_materno', 100)->nullable();
            $t->string('telefono', 30)->nullable();
            $t->string('correo_contacto', 255)->nullable();
            $t->timestamp('fecha_creacion')->useCurrent();
            $t->timestamp('fecha_actualizacion')->useCurrent()->useCurrentOnUpdate();
            $t->unique(['id_tipo_documento', 'numero_documento'], 'personas_documento_unique');
        });

        Schema::create('usuarios', function (Blueprint $t) {
            $t->id();
            $t->foreignId('id_persona')->unique()->constrained('personas');
            $t->string('correo', 255)->unique();
            $t->timestamp('fecha_verificacion_correo')->nullable();
            $t->string('contrasena', 255);
            $t->boolean('activo')->default(true);
            $t->timestamp('fecha_creacion')->useCurrent();
            $t->timestamp('fecha_actualizacion')->useCurrent()->useCurrentOnUpdate();
        });

        Schema::create('autenticacion_dos_factores', function (Blueprint $t) {
            $t->unsignedBigInteger('id_usuario')->primary();
            $t->text('secreto');
            $t->timestamp('fecha_confirmacion')->nullable();
            $t->timestamp('fecha_generacion_codigos')->nullable();
            $t->timestamp('fecha_creacion')->useCurrent();
            $t->foreign('id_usuario')->references('id')->on('usuarios')->cascadeOnDelete();
        });

        Schema::create('codigos_respaldo', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('id_usuario');
            $t->string('codigo_hash', 255);
            $t->timestamp('fecha_uso')->nullable();
            $t->foreign('id_usuario')->references('id_usuario')->on('autenticacion_dos_factores')->cascadeOnDelete();
            $t->index(['id_usuario', 'fecha_uso'], 'codigos_respaldo_usuario_uso_index');
        });

        Schema::create('roles', function (Blueprint $t) {
            $t->id();
            $t->string('codigo', 255)->unique();
            $t->string('nombre', 255);
        });

        Schema::create('roles_usuario', function (Blueprint $t) {
            $t->foreignId('id_usuario')->constrained('usuarios');
            $t->foreignId('id_rol')->constrained('roles');
            $t->primary(['id_usuario', 'id_rol']);
        });

        Schema::create('codigos_restablecimiento', function (Blueprint $t) {
            $t->unsignedBigInteger('id_usuario')->primary();
            $t->string('codigo_hash', 255);
            $t->unsignedTinyInteger('intentos')->default(0);
            $t->timestamp('fecha_creacion')->useCurrent();
            $t->foreign('id_usuario')->references('id')->on('usuarios')->cascadeOnDelete();
        });
        DB::statement('ALTER TABLE codigos_restablecimiento ADD CONSTRAINT codigos_restablecimiento_intentos_valido CHECK (intentos <= 5)');

        Schema::create('clientes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('id_persona')->unique()->constrained('personas');
            $t->timestamp('fecha_creacion')->useCurrent();
        });

        Schema::create('empleados', function (Blueprint $t) {
            $t->id();
            $t->foreignId('id_usuario')->unique()->constrained('usuarios');
            $t->boolean('admite_reservas')->default(false);
            $t->string('imagen_ruta', 255)->nullable();
            $t->boolean('activo')->default(true);
            $t->timestamp('fecha_creacion')->useCurrent();
            $t->timestamp('fecha_actualizacion')->useCurrent()->useCurrentOnUpdate();
        });

        // ===================== ESTUDIO Y AGENDA =====================
        Schema::create('configuracion_estudio', function (Blueprint $t) {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedInteger('anticipacion_recordatorio_min')->default(1440);
            $t->decimal('monto_por_punto', 12, 2);
        });
        DB::statement('ALTER TABLE configuracion_estudio ADD CONSTRAINT configuracion_estudio_fila_unica CHECK (id = 1)');
        DB::statement('ALTER TABLE configuracion_estudio ADD CONSTRAINT configuracion_estudio_anticipacion_positiva CHECK (anticipacion_recordatorio_min > 0)');
        DB::statement('ALTER TABLE configuracion_estudio ADD CONSTRAINT configuracion_monto_por_punto_positivo CHECK (monto_por_punto > 0)');

        Schema::create('canales_notificacion', function (Blueprint $t) {
            $t->id();
            $t->string('codigo', 50)->unique();
            $t->string('nombre', 100);
            $t->boolean('activo')->default(true);
        });

        Schema::create('horarios_estudio', function (Blueprint $t) {
            $t->id();
            $t->unsignedTinyInteger('dia_semana');
            $t->time('hora_inicio');
            $t->time('hora_fin');
            $t->unique(['dia_semana', 'hora_inicio'], 'horarios_estudio_dia_inicio_unique');
        });
        DB::statement('ALTER TABLE horarios_estudio ADD CONSTRAINT horarios_estudio_dia_valido CHECK (dia_semana BETWEEN 1 AND 7)');
        DB::statement('ALTER TABLE horarios_estudio ADD CONSTRAINT horarios_estudio_horas_validas CHECK (hora_fin > hora_inicio)');

        Schema::create('cierres_estudio', function (Blueprint $t) {
            $t->id();
            $t->date('fecha')->index('cierres_estudio_fecha_index');
            $t->time('hora_inicio')->nullable();
            $t->time('hora_fin')->nullable();
            $t->string('motivo', 255);
            $t->timestamp('fecha_creacion')->useCurrent();
        });
        DB::statement('ALTER TABLE cierres_estudio ADD CONSTRAINT cierres_estudio_horas_validas CHECK ((hora_inicio IS NULL AND hora_fin IS NULL) OR (hora_inicio IS NOT NULL AND hora_fin IS NOT NULL AND hora_fin > hora_inicio))');

        Schema::create('horarios_empleados', function (Blueprint $t) {
            $t->id();
            $t->foreignId('id_empleado')->constrained('empleados');
            $t->unsignedTinyInteger('dia_semana');
            $t->time('hora_inicio');
            $t->time('hora_fin');
            $t->unique(['id_empleado', 'dia_semana', 'hora_inicio'], 'horarios_empleados_empleado_dia_inicio_unique');
        });
        DB::statement('ALTER TABLE horarios_empleados ADD CONSTRAINT horarios_empleados_dia_valido CHECK (dia_semana BETWEEN 1 AND 7)');
        DB::statement('ALTER TABLE horarios_empleados ADD CONSTRAINT horarios_empleados_horas_validas CHECK (hora_fin > hora_inicio)');

        Schema::create('ausencias_empleados', function (Blueprint $t) {
            $t->id();
            $t->foreignId('id_empleado')->constrained('empleados');
            $t->dateTime('fecha_inicio');
            $t->dateTime('fecha_fin');
            $t->string('motivo', 255);
            $t->timestamp('fecha_creacion')->useCurrent();
            $t->index(['id_empleado', 'fecha_inicio', 'fecha_fin'], 'ausencias_empleados_rango_index');
        });
        DB::statement('ALTER TABLE ausencias_empleados ADD CONSTRAINT ausencias_empleados_fechas_validas CHECK (fecha_fin > fecha_inicio)');

        Schema::create('servicios', function (Blueprint $t) {
            $t->id();
            $t->string('nombre', 255)->unique();
            $t->decimal('precio', 12, 2);
            $t->unsignedSmallInteger('duracion_minutos');
            $t->text('descripcion')->nullable();
            $t->string('imagen_ruta', 255)->nullable();
            $t->boolean('activo')->default(true);
            $t->timestamp('fecha_creacion')->useCurrent();
            $t->timestamp('fecha_actualizacion')->useCurrent()->useCurrentOnUpdate();
        });
        DB::statement('ALTER TABLE servicios ADD CONSTRAINT servicios_precio_valido CHECK (precio >= 0)');
        DB::statement('ALTER TABLE servicios ADD CONSTRAINT servicios_duracion_positiva CHECK (duracion_minutos > 0)');

        Schema::create('servicios_por_empleado', function (Blueprint $t) {
            $t->foreignId('id_empleado')->constrained('empleados');
            $t->foreignId('id_servicio')->constrained('servicios');
            $t->primary(['id_empleado', 'id_servicio']);
        });

        // ===================== FIDELIZACION (NIVELES) =====================
        Schema::create('niveles_fidelizacion', function (Blueprint $t) {
            $t->id();
            $t->string('nombre', 100)->unique();
            $t->unsignedInteger('puntos_minimos')->unique();
            $t->decimal('porcentaje_descuento', 5, 2);
            $t->boolean('activo')->default(true);
        });
        DB::statement('ALTER TABLE niveles_fidelizacion ADD CONSTRAINT niveles_porcentaje_valido CHECK (porcentaje_descuento BETWEEN 0 AND 100)');

        // ===================== CITAS =====================
        Schema::create('citas', function (Blueprint $t) {
            $t->id();
            $t->foreignId('id_cliente')->constrained('clientes');
            $t->foreignId('id_usuario_creador')->constrained('usuarios');
            $t->foreignId('id_nivel')->nullable()->constrained('niveles_fidelizacion');
            $t->date('fecha');
            $t->enum('origen', ['web', 'recepcion', 'whatsapp', 'otro']);
            $t->unsignedInteger('numero_revision')->default(1);
            $t->enum('estado', ['confirmada', 'completada', 'cancelada', 'no_asistio'])->default('confirmada');
            $t->timestamp('fecha_creacion')->useCurrent();
            $t->timestamp('fecha_actualizacion')->useCurrent()->useCurrentOnUpdate();
            $t->index(['fecha', 'estado'], 'citas_fecha_estado');
        });
        DB::statement('ALTER TABLE citas ADD CONSTRAINT citas_revision_positiva CHECK (numero_revision > 0)');

        Schema::create('servicios_cita', function (Blueprint $t) {
            $t->id();
            $t->foreignId('id_cita')->constrained('citas');
            $t->foreignId('id_servicio')->constrained('servicios');
            $t->foreignId('id_empleado')->constrained('empleados');
            $t->time('hora_inicio');
            $t->unsignedSmallInteger('duracion_minutos');
            $t->decimal('precio_lista', 12, 2);
            $t->decimal('monto_descuento_automatico', 12, 2)->default(0.00);
            $t->dateTime('fecha_inicio_real')->nullable();
            $t->dateTime('fecha_fin_real')->nullable();
            $t->enum('estado_servicio', ['pendiente', 'en_proceso', 'realizado', 'cancelado', 'no_realizado'])->default('pendiente');
            $t->text('motivo_estado_servicio')->nullable();
            $t->index('id_cita', 'servicios_cita_cita_index');
            $t->index(['id_empleado', 'hora_inicio', 'estado_servicio', 'id_cita'], 'servicios_cita_empleado_horario');
        });
        DB::statement('ALTER TABLE servicios_cita ADD CONSTRAINT servicios_cita_fechas_reales_validas CHECK (fecha_fin_real IS NULL OR fecha_inicio_real IS NULL OR fecha_fin_real >= fecha_inicio_real)');
        DB::statement('ALTER TABLE servicios_cita ADD CONSTRAINT servicios_cita_horario_valido CHECK (duracion_minutos > 0 AND TIME_TO_SEC(hora_inicio) >= 0 AND (TIME_TO_SEC(hora_inicio) + duracion_minutos * 60) <= 86400)');
        DB::statement('ALTER TABLE servicios_cita ADD CONSTRAINT servicios_cita_precios_validos CHECK (precio_lista >= 0 AND monto_descuento_automatico >= 0 AND monto_descuento_automatico <= precio_lista)');

        Schema::create('motivos_descuento', function (Blueprint $t) {
            $t->id();
            $t->string('nombre', 255)->unique();
            $t->boolean('activo')->default(true);
        });

        Schema::create('descuentos_manuales_servicio', function (Blueprint $t) {
            $t->unsignedBigInteger('id_servicio_cita')->primary();
            $t->foreignId('id_motivo_descuento')->nullable()->constrained('motivos_descuento');
            $t->foreignId('id_usuario')->constrained('usuarios');
            $t->decimal('monto', 12, 2);
            $t->text('nota')->nullable();
            $t->timestamp('fecha_creacion')->useCurrent();
            $t->foreign('id_servicio_cita', 'descuentos_manuales_servicio_foreign')->references('id')->on('servicios_cita');
        });
        DB::statement('ALTER TABLE descuentos_manuales_servicio ADD CONSTRAINT descuentos_manuales_monto_positivo CHECK (monto > 0)');
        DB::statement('ALTER TABLE descuentos_manuales_servicio ADD CONSTRAINT descuentos_manuales_motivo_o_nota CHECK (id_motivo_descuento IS NOT NULL OR (nota IS NOT NULL AND CHAR_LENGTH(TRIM(nota)) > 0))');

        Schema::create('historial_cita', function (Blueprint $t) {
            $t->id();
            $t->foreignId('id_cita')->constrained('citas');
            $t->foreignId('id_usuario_responsable')->nullable()->constrained('usuarios');
            $t->unsignedInteger('numero_revision');
            $t->enum('tipo_cambio', ['creacion', 'reprogramacion', 'cancelacion', 'cambio_servicio', 'completada', 'no_asistio']);
            $t->json('detalle_cambios');
            $t->text('motivo')->nullable();
            $t->timestamp('fecha_creacion')->useCurrent();
            $t->unique(['id_cita', 'numero_revision'], 'historial_cita_id_cita_revision_unique');
        });
        DB::statement('ALTER TABLE historial_cita ADD CONSTRAINT historial_revision_positiva CHECK (numero_revision > 0)');
        DB::statement("ALTER TABLE historial_cita ADD CONSTRAINT historial_motivo_cancelacion CHECK (tipo_cambio <> 'cancelacion' OR (motivo IS NOT NULL AND CHAR_LENGTH(TRIM(motivo)) > 0))");

        Schema::create('notas_servicio', function (Blueprint $t) {
            $t->unsignedBigInteger('id_servicio_cita')->primary();
            $t->text('descripcion_tratamiento')->nullable();
            $t->text('observaciones')->nullable();
            $t->timestamp('fecha_creacion')->useCurrent();
            $t->timestamp('fecha_actualizacion')->useCurrent()->useCurrentOnUpdate();
            $t->foreign('id_servicio_cita', 'notas_servicio_id_servicio_cita_foreign')->references('id')->on('servicios_cita');
        });

        Schema::create('notificaciones', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('id_cita');
            $t->unsignedInteger('revision_cita');
            $t->foreignId('id_canal')->constrained('canales_notificacion');
            $t->enum('tipo', ['recordatorio', 'confirmacion', 'reprogramacion', 'cancelacion']);
            $t->dateTime('fecha_programada');
            $t->dateTime('fecha_envio')->nullable();
            $t->enum('estado', ['pendiente', 'enviada', 'fallida', 'descartada'])->default('pendiente');
            $t->foreign(['id_cita', 'revision_cita'], 'notificaciones_historial_cita_foreign')
                ->references(['id_cita', 'numero_revision'])
                ->on('historial_cita');
            $t->unique(['id_cita', 'revision_cita', 'tipo', 'id_canal'], 'notificaciones_deduplicacion_unique');
            $t->index(['estado', 'fecha_programada'], 'notificaciones_estado_fecha_programada_index');
        });

        // ===================== COBROS Y PUNTOS =====================
        Schema::create('metodos_pago', function (Blueprint $t) {
            $t->id();
            $t->string('codigo', 255)->unique();
            $t->string('nombre', 255);
            $t->boolean('activo')->default(true);
        });

        Schema::create('cobros', function (Blueprint $t) {
            $t->id();
            $t->foreignId('id_cita')->constrained('citas');
            $t->foreignId('id_metodo_pago')->constrained('metodos_pago');
            $t->foreignId('id_usuario_creador')->constrained('usuarios');
            $t->decimal('importe', 12, 2);
            $t->string('referencia_pago', 255)->nullable();
            $t->dateTime('fecha_cobro');
            $t->index('id_cita', 'cobros_id_cita_index');
        });
        DB::statement('ALTER TABLE cobros ADD CONSTRAINT cobros_importe_positivo CHECK (importe > 0)');

        Schema::create('anulaciones_cobro', function (Blueprint $t) {
            $t->unsignedBigInteger('id_cobro')->primary();
            $t->foreignId('id_usuario')->constrained('usuarios');
            $t->text('motivo');
            $t->timestamp('fecha_creacion')->useCurrent();
            $t->foreign('id_cobro', 'anulaciones_cobro_id_cobro_foreign')->references('id')->on('cobros');
        });
        DB::statement('ALTER TABLE anulaciones_cobro ADD CONSTRAINT anulaciones_cobro_motivo_valido CHECK (CHAR_LENGTH(TRIM(motivo)) > 0)');

        Schema::create('movimientos_puntos', function (Blueprint $t) {
            $t->id();
            $t->foreignId('id_cliente')->constrained('clientes');
            $t->foreignId('id_cobro')->nullable()->constrained('cobros');
            $t->foreignId('id_usuario_creador')->constrained('usuarios');
            $t->enum('tipo', ['ganado', 'reversion', 'ajuste']);
            $t->integer('puntos');
            $t->text('motivo')->nullable();
            $t->timestamp('fecha_creacion')->useCurrent();
            $t->index(['id_cliente', 'fecha_creacion'], 'movimientos_puntos_cliente_fecha');
        });
        DB::statement("ALTER TABLE movimientos_puntos ADD UNIQUE KEY movimientos_puntos_cobro_origen_unico (id_cobro, (CASE WHEN tipo IN ('ganado', 'reversion') THEN tipo ELSE NULL END))");
        DB::statement("ALTER TABLE movimientos_puntos ADD CONSTRAINT movimientos_puntos_tipo_y_signo_validos CHECK ((tipo = 'ganado' AND id_cobro IS NOT NULL AND puntos >= 0) OR (tipo = 'reversion' AND id_cobro IS NOT NULL AND puntos <= 0) OR (tipo = 'ajuste' AND puntos <> 0 AND motivo IS NOT NULL AND CHAR_LENGTH(TRIM(motivo)) > 0))");

        // ===================== INVENTARIO =====================
        Schema::create('categorias_inventario', function (Blueprint $t) {
            $t->id();
            $t->string('nombre', 255)->unique();
        });

        Schema::create('insumos', function (Blueprint $t) {
            $t->id();
            $t->foreignId('id_categoria')->constrained('categorias_inventario');
            $t->string('nombre', 255)->unique();
            $t->unsignedInteger('existencias_actuales')->default(0);
            $t->unsignedInteger('existencias_minimas')->default(0);
            $t->boolean('activo')->default(true);
            $t->timestamp('fecha_creacion')->useCurrent();
            $t->timestamp('fecha_actualizacion')->useCurrent()->useCurrentOnUpdate();
        });

        Schema::create('movimientos_inventario', function (Blueprint $t) {
            $t->id();
            $t->foreignId('id_insumo')->constrained('insumos');
            $t->foreignId('id_usuario_creador')->constrained('usuarios');
            $t->enum('tipo_movimiento', ['entrada', 'salida', 'devolucion', 'ajuste']);
            $t->integer('variacion_cantidad');
            $t->integer('existencias_despues');
            $t->text('motivo');
            $t->timestamp('fecha_creacion')->useCurrent();
        });
        DB::statement('ALTER TABLE movimientos_inventario ADD CONSTRAINT movimientos_inventario_existencias_validas CHECK (existencias_despues >= 0)');
        DB::statement("ALTER TABLE movimientos_inventario ADD CONSTRAINT movimientos_inventario_signo_valido CHECK ((tipo_movimiento IN ('entrada', 'devolucion') AND variacion_cantidad > 0) OR (tipo_movimiento = 'salida' AND variacion_cantidad < 0) OR (tipo_movimiento = 'ajuste' AND variacion_cantidad <> 0))");

        Schema::create('entregas_insumos', function (Blueprint $t) {
            $t->id();
            $t->foreignId('id_empleado')->constrained('empleados');
            $t->foreignId('id_usuario_creador')->constrained('usuarios');
            $t->string('observacion', 255)->nullable();
            $t->timestamp('fecha_creacion')->useCurrent();
        });

        Schema::create('asignaciones_insumos', function (Blueprint $t) {
            $t->unsignedBigInteger('id_movimiento')->primary();
            $t->foreignId('id_entrega')->constrained('entregas_insumos');
            $t->enum('estado', ['en_uso', 'agotado', 'devuelto', 'perdido'])->default('en_uso');
            $t->dateTime('fecha_cierre')->nullable();
            $t->unsignedBigInteger('id_movimiento_devolucion')->nullable()->unique();
            $t->foreign('id_movimiento', 'asignaciones_insumos_movimiento_foreign')->references('id')->on('movimientos_inventario');
            $t->foreign('id_movimiento_devolucion', 'asignaciones_insumos_devolucion_foreign')->references('id')->on('movimientos_inventario');
        });
        DB::statement("ALTER TABLE asignaciones_insumos ADD CONSTRAINT asignaciones_cierre_valido CHECK ((estado = 'en_uso' AND fecha_cierre IS NULL) OR (estado <> 'en_uso' AND fecha_cierre IS NOT NULL))");
        DB::statement("ALTER TABLE asignaciones_insumos ADD CONSTRAINT asignaciones_devolucion_valida CHECK ((estado = 'devuelto' AND id_movimiento_devolucion IS NOT NULL) OR (estado <> 'devuelto' AND id_movimiento_devolucion IS NULL))");
    }

    public function down(): void
    {
        foreach ([
            'asignaciones_insumos',
            'entregas_insumos',
            'movimientos_inventario',
            'insumos',
            'categorias_inventario',
            'movimientos_puntos',
            'anulaciones_cobro',
            'cobros',
            'metodos_pago',
            'notificaciones',
            'notas_servicio',
            'historial_cita',
            'descuentos_manuales_servicio',
            'motivos_descuento',
            'servicios_cita',
            'citas',
            'niveles_fidelizacion',
            'servicios_por_empleado',
            'servicios',
            'ausencias_empleados',
            'horarios_empleados',
            'cierres_estudio',
            'horarios_estudio',
            'canales_notificacion',
            'configuracion_estudio',
            'empleados',
            'clientes',
            'codigos_restablecimiento',
            'roles_usuario',
            'roles',
            'codigos_respaldo',
            'autenticacion_dos_factores',
            'usuarios',
            'personas',
            'tipos_documento',
        ] as $tabla) {
            Schema::dropIfExists($tabla);
        }
    }
};
