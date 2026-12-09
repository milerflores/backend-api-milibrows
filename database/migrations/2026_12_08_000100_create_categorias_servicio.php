<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Categorías solo para ordenar y agrupar el catálogo de servicios.
        Schema::create('categorias_servicio', function (Blueprint $t) {
            $t->id();
            $t->string('nombre', 100)->unique();
            $t->unsignedSmallInteger('orden')->default(0);
        });

        Schema::table('servicios', function (Blueprint $t) {
            $t->foreignId('id_categoria')->nullable()->after('id')->constrained('categorias_servicio');
        });
    }

    public function down(): void
    {
        Schema::table('servicios', function (Blueprint $t) {
            $t->dropConstrainedForeignId('id_categoria');
        });
        Schema::dropIfExists('categorias_servicio');
    }
};
