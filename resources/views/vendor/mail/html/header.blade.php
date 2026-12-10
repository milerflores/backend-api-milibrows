@props(['url'])
<tr>
<td class="header">
<a href="{{ $url }}" style="display: inline-block;">
<img src="{{ rtrim(config('app.url'), '/') }}/img/logo-correo.png" alt="{{ config('app.name') }}" width="220" height="36" style="display: block; width: 220px; max-width: 100%; height: auto; border: 0;">
</a>
</td>
</tr>
