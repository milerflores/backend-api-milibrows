<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ServicioCita extends Model
{
    protected $table = 'servicios_cita';

    protected $guarded = ['id'];

    protected $attributes = [
        'estado_servicio' => 'pendiente',
        'monto_descuento_automatico' => '0.00',
    ];

    protected $appends = ['precio_final'];

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'precio_lista' => 'decimal:2',
            'monto_descuento_automatico' => 'decimal:2',
            'duracion_minutos' => 'integer',
            'fecha_inicio_real' => 'immutable_datetime',
            'fecha_fin_real' => 'immutable_datetime',
        ];
    }

    public function getPrecioFinalAttribute(): string
    {
        $lista = (float) $this->precio_lista;
        $auto = (float) $this->monto_descuento_automatico;
        $manual = $this->relationLoaded('descuentoManual')
            ? (float) ($this->descuentoManual?->monto ?? 0)
            : (float) ($this->descuentoManual()->value('monto') ?? 0);

        return number_format(max(0.0, round($lista - $auto - $manual, 2)), 2, '.', '');
    }

    public function cita()
    {
        return $this->belongsTo(Cita::class, 'id_cita');
    }

    public function servicio()
    {
        return $this->belongsTo(Servicio::class, 'id_servicio');
    }

    public function empleado()
    {
        return $this->belongsTo(Empleado::class, 'id_empleado');
    }

    public function descuentoManual()
    {
        return $this->hasOne(DescuentoManualServicio::class, 'id_servicio_cita');
    }

    public function nota()
    {
        return $this->hasOne(NotaServicio::class, 'id_servicio_cita');
    }
}
