<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $titulo }} - {{ config('app.name') }}</title>
    <style>
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; background: #FAF8F5; color: #2B2B2B; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; }
        main { width: min(92vw, 460px); padding: 40px 32px; background: #fff; border: 1px solid #E8E5E0; border-radius: 20px; text-align: center; box-shadow: 0 8px 30px rgb(26 26 26 / 6%); }
        img { width: 180px; height: auto; }
        .icono { width: 56px; height: 56px; margin: 28px auto 8px; display: grid; place-items: center; border-radius: 50%; font-size: 28px; }
        .ok { background: #D1FAE5; color: #064E3B; }
        .error { background: #FFE4E6; color: #881337; }
        h1 { margin: 12px 0 8px; font-size: 24px; color: #1A1A1A; }
        p { margin: 0 0 24px; line-height: 1.55; color: #6F6B64; }
        a.boton { display: inline-block; padding: 12px 28px; border-radius: 999px; background: #1A1A1A; color: #fff; font-weight: 600; text-decoration: none; }
        small { display: block; margin-top: 28px; font-size: 12px; color: #6F6B64; }
    </style>
</head>
<body>
<main>
    <img src="{{ rtrim(config('app.url'), '/') }}/img/logo-correo.png" alt="{{ config('app.name') }}">
    <div class="icono {{ $exito ? 'ok' : 'error' }}" aria-hidden="true">{{ $exito ? '✓' : '!' }}</div>
    <h1>{{ $titulo }}</h1>
    <p>{{ $mensaje }}</p>
    <a class="boton" href="{{ config('milibrows.frontend_url') }}">Ir al portal de reservas</a>
    <small>{{ config('milibrows.pie_correo') }}</small>
</main>
</body>
</html>
