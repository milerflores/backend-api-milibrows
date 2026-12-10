<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * La verificación de correo se exige a partir de ahora a los clientes que se registran.
     * Las cuentas creadas antes se consideran verificadas para no bloquear sus reservas
     * (incluidas las cuentas de prueba @milibrows.test, que no reciben correos).
     */
    public function up(): void
    {
        DB::table('usuarios')
            ->whereNull('fecha_verificacion_correo')
            ->update(['fecha_verificacion_correo' => now()]);
    }

    public function down(): void
    {
        // Sin reversión: no es posible distinguir las cuentas que se verificaron después.
    }
};
