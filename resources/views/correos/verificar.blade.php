<x-mail::message>
# ¡Bienvenida, {{ $nombre }}!

Gracias por crear tu cuenta en {{ config('app.name') }}. Para poder reservar citas, confirma que este correo es tuyo.

<x-mail::button :url="$url">
Verificar mi correo
</x-mail::button>

El enlace vence en {{ $horas }} horas. Si vence, inicia sesión en el portal de reservas y solicita uno nuevo.

Si no creaste esta cuenta, ignora este correo.

<x-slot:subcopy>
Si el botón no funciona, copia y pega este enlace en tu navegador: <span class="break-all">[{{ $url }}]({{ $url }})</span>
</x-slot:subcopy>
</x-mail::message>
