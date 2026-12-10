<?php

use App\Models\Aviso;
use App\Modules\Avisos\AvisosService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

// Envía directamente (sin cola), para poder ejecutarlo desde Heroku Scheduler
// sin un dyno worker: php artisan avisos:enviar
Artisan::command('avisos:enviar', function (AvisosService $servicio) {
    $total = 0;
    Aviso::where('estado', 'pendiente')
        ->where('fecha_programada', '<=', now())
        ->orderBy('id')
        ->chunkById(100, function ($avisos) use ($servicio, &$total) {
            foreach ($avisos as $aviso) {
                $servicio->enviar($aviso->id);
                $total++;
            }
        });
    $this->info("Avisos procesados: {$total}");
})->purpose('Enviar avisos vigentes pendientes');
Schedule::command('avisos:enviar')->everyMinute()->withoutOverlapping();

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');
