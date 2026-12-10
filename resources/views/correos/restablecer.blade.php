<x-mail::message>
# Hola, {{ $nombre }}

Recibimos una solicitud para restablecer la contraseña de tu cuenta en {{ config('app.name') }}.

<x-mail::button :url="$url">
Restablecer contraseña
</x-mail::button>

El enlace vence en {{ $minutos }} minutos y solo se puede usar una vez.

Si no solicitaste este cambio, ignora este correo: tu contraseña actual seguirá funcionando.

<x-slot:subcopy>
Si el botón no funciona, copia y pega este enlace en tu navegador: <span class="break-all">[{{ $url }}]({{ $url }})</span>
</x-slot:subcopy>
</x-mail::message>
