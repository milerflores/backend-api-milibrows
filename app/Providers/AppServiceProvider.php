<?php

namespace App\Providers;

use App\Modules\Acceso\GestorRestablecimiento;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Fortify\Fortify;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        Fortify::ignoreRoutes();
        $this->app->extend('auth.password', fn ($manager, $app) => new GestorRestablecimiento($app));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // El personal restablece su contraseña en el panel interno; los clientes, en el portal.
        ResetPassword::createUrlUsing(function ($user, $token) {
            $base = $user->es('administracion', 'recepcion', 'estilista')
                ? config('milibrows.panel_url')
                : config('milibrows.frontend_url');

            return rtrim($base, '/').'/restablecer-contrasena?'.http_build_query(['token' => $token, 'correo' => $user->correo]);
        });
        ResetPassword::toMailUsing(function ($user, string $token) {
            $url = call_user_func(ResetPassword::$createUrlCallback, $user, $token);

            return (new MailMessage)
                ->subject('Restablecer contraseña - '.config('app.name'))
                ->markdown('correos.restablecer', [
                    'url' => $url,
                    'nombre' => $user->persona?->nombre ?? 'usuario',
                    'minutos' => config('auth.passwords.'.config('auth.defaults.passwords').'.expire', 60),
                ]);
        });
        RateLimiter::for('acceso', fn (Request $r) => [
            Limit::perMinute(5)->by($r->ip().'|'.mb_strtolower((string) $r->input('correo'))),
            Limit::perMinute(20)->by('ip:'.$r->ip()),
        ]);
    }
}
