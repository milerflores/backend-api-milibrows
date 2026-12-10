<x-mail::message>
# {{ $titulo }}

Hola, {{ $nombre }}.

{{ $mensaje }}

@if ($inicio)
<x-mail::panel>
**Fecha:** {{ ucfirst($inicio->locale('es')->isoFormat('dddd D [de] MMMM [de] YYYY')) }}<br>
**Hora:** {{ $inicio->format('H:i') }}@if ($fin) – {{ $fin->format('H:i') }}@endif
@if ($estilista)
<br>**Estilista:** {{ $estilista }}
@endif
</x-mail::panel>
@endif

<x-mail::table>
| Servicio | Duración | Precio |
| :------- | :------: | -----: |
@foreach ($servicios as $s)
| {{ $s->servicio?->nombre ?? 'Servicio' }} | {{ $s->duracion_minutos }} min | S/ {{ $s->precio_final }} |
@endforeach
</x-mail::table>

<x-mail::button :url="config('milibrows.frontend_url')">
{{ $tipo === 'cancelacion' ? 'Reservar una nueva cita' : 'Ver mis citas' }}
</x-mail::button>

@if ($tipo !== 'cancelacion')
Si necesitas cancelar o reprogramar, puedes hacerlo desde el portal de reservas.
@endif
</x-mail::message>
