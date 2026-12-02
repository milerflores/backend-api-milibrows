<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class Cobro extends Model
{
    protected $table = 'cobros';

    protected $guarded = ['id'];

    protected $appends = ['anulado'];

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'importe' => 'decimal:2',
            'fecha_cobro' => 'datetime',
        ];
    }

    public function getAnuladoAttribute(): bool
    {
        return $this->relationLoaded('anulacion')
            ? $this->anulacion !== null
            : $this->anulacion()->exists();
    }

    public function scopeVigentes(Builder $query): Builder
    {
        return $query->whereDoesntHave('anulacion');
    }

    public function scopeAnulados(Builder $query): Builder
    {
        return $query->whereHas('anulacion');
    }

    public function cita()
    {
        return $this->belongsTo(Cita::class, 'id_cita');
    }

    public function metodo()
    {
        return $this->belongsTo(MetodoPago::class, 'id_metodo_pago');
    }

    public function creador()
    {
        return $this->belongsTo(User::class, 'id_usuario_creador');
    }

    public function anulacion()
    {
        return $this->hasOne(AnulacionCobro::class, 'id_cobro');
    }

    public function movimientosPuntos()
    {
        return $this->hasMany(MovimientoPuntos::class, 'id_cobro');
    }
}
