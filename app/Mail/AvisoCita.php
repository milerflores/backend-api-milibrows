<?php

namespace App\Mail;

use App\Models\Cita;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class AvisoCita extends Mailable
{
    private const TEXTOS = [
        'confirmacion' => ['Cita confirmada', 'Tu cita fue registrada y está confirmada. Estos son los detalles:'],
        'reprogramacion' => ['Cita reprogramada', 'Tu cita fue reprogramada. Estos son los nuevos detalles:'],
        'recordatorio' => ['Recordatorio de cita', 'Te recordamos que tienes una cita próximamente:'],
        'cancelacion' => ['Cita cancelada', 'Tu cita fue cancelada. Si deseas, puedes reservar una nueva desde el portal de reservas.'],
    ];

    public function __construct(public Cita $cita, public string $tipo) {}

    public function envelope(): Envelope
    {
        [$titulo] = self::TEXTOS[$this->tipo] ?? self::TEXTOS['recordatorio'];

        return new Envelope(subject: $titulo.' - '.config('app.name'));
    }

    public function content(): Content
    {
        [$titulo, $mensaje] = self::TEXTOS[$this->tipo] ?? self::TEXTOS['recordatorio'];
        $c = $this->cita->loadMissing(['servicios.servicio', 'servicios.empleado.usuario.persona', 'cliente.persona']);
        $activos = $this->tipo === 'cancelacion'
            ? $c->servicios
            : $c->servicios->whereIn('estado_servicio', ['pendiente', 'en_proceso', 'realizado']);

        return new Content(markdown: 'correos.cita', with: [
            'tipo' => $this->tipo,
            'titulo' => $titulo,
            'mensaje' => $mensaje,
            'nombre' => $c->cliente?->persona?->nombre ?? 'cliente',
            'inicio' => $c->fechaHoraInicio(),
            'fin' => $c->fechaHoraFin(),
            'estilista' => $activos->first()?->empleado?->usuario?->persona?->nombre_completo,
            'servicios' => $activos->isNotEmpty() ? $activos : $c->servicios,
        ]);
    }
}
