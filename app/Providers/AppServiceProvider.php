<?php

namespace App\Providers;

use App\Modules\Acceso\GestorRestablecimiento;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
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
                ->action('Restablecer contraseña', $url)
                ->markdown('correos.restablecer', [
                    'url' => $url,
                    'nombre' => $user->persona?->nombre ?? 'usuario',
                    'minutos' => config('auth.passwords.'.config('auth.defaults.passwords').'.expire', 60),
                ]);
        });
        // El enlace apunta a la API (no al frontend) para que funcione igual al abrir el correo
        // desde la web o desde el celular. Se firma como ruta relativa porque Heroku termina
        // HTTPS en su proxy y el esquema que ve la aplicación puede no coincidir.
        VerifyEmail::createUrlUsing(function ($user) {
            $ruta = URL::temporarySignedRoute(
                'acceso.verificar-correo',
                now()->addHours(config('milibrows.verificacion_horas')),
                ['id' => $user->getKey(), 'hash' => sha1($user->getEmailForVerification())],
                absolute: false,
            );

            return rtrim(config('app.url'), '/').$ruta;
        });
        VerifyEmail::toMailUsing(fn ($user, string $url) => (new MailMessage)
            ->subject('Verifica tu correo - '.config('app.name'))
            ->action('Verificar mi correo', $url)
            ->markdown('correos.verificar', [
                'url' => $url,
                'nombre' => $user->persona?->nombre ?? 'cliente',
                'horas' => config('milibrows.verificacion_horas'),
            ]));
        RateLimiter::for('acceso', fn (Request $r) => [
            Limit::perMinute(5)->by($r->ip().'|'.mb_strtolower((string) $r->input('correo'))),
            Limit::perMinute(20)->by('ip:'.$r->ip()),
        ]);
    }
}
