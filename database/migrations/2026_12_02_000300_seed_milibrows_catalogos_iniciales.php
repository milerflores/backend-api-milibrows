<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('tipos_documento')->insertOrIgnore([
            ['codigo' => 'DNI', 'nombre' => 'Documento Nacional de Identidad', 'activo' => 1],
            ['codigo' => 'CE', 'nombre' => 'Carné de Extranjería', 'activo' => 1],
            ['codigo' => 'PAS', 'nombre' => 'Pasaporte', 'activo' => 1],
        ]);

        DB::table('roles')->insertOrIgnore([
            ['codigo' => 'administracion', 'nombre' => 'Administración'],
            ['codigo' => 'recepcion', 'nombre' => 'Recepción'],
            ['codigo' => 'estilista', 'nombre' => 'Estilista'],
            ['codigo' => 'cliente', 'nombre' => 'Cliente'],
        ]);

        DB::table('configuracion_estudio')->insertOrIgnore([
            ['id' => 1, 'anticipacion_recordatorio_min' => 1440, 'monto_por_punto' => 1.00],
        ]);

        DB::table('canales_notificacion')->insertOrIgnore([
            ['codigo' => 'correo', 'nombre' => 'Correo electrónico', 'activo' => 1],
            ['codigo' => 'whatsapp', 'nombre' => 'WhatsApp', 'activo' => 0],
            ['codigo' => 'sms', 'nombre' => 'SMS', 'activo' => 0],
        ]);

        foreach (range(1, 6) as $dia) {
            DB::table('horarios_estudio')->insertOrIgnore([
                'dia_semana' => $dia,
                'hora_inicio' => '10:00:00',
                'hora_fin' => '22:00:00',
            ]);
        }

        DB::table('metodos_pago')->insertOrIgnore([
            ['codigo' => 'efectivo', 'nombre' => 'Efectivo', 'activo' => 1],
            ['codigo' => 'yape', 'nombre' => 'Yape', 'activo' => 1],
            ['codigo' => 'plin', 'nombre' => 'Plin', 'activo' => 1],
            ['codigo' => 'tarjeta', 'nombre' => 'Tarjeta', 'activo' => 1],
            ['codigo' => 'transferencia', 'nombre' => 'Transferencia', 'activo' => 1],
        ]);

        DB::table('niveles_fidelizacion')->insertOrIgnore([
            ['nombre' => 'Glow', 'puntos_minimos' => 0, 'porcentaje_descuento' => 5.00, 'activo' => 1],
            ['nombre' => 'Golden', 'puntos_minimos' => 100, 'porcentaje_descuento' => 15.00, 'activo' => 1],
            ['nombre' => 'VIP', 'puntos_minimos' => 500, 'porcentaje_descuento' => 25.00, 'activo' => 1],
        ]);

        DB::table('categorias_inventario')->insertOrIgnore([
            ['nombre' => 'Insumos generales'],
        ]);
    }

    public function down(): void
    {
        // Catálogos iniciales se eliminan al revertir las tablas en 000100.
    }
};
