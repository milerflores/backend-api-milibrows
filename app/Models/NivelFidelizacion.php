<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class NivelFidelizacion extends Model
{
    protected $table = 'niveles_fidelizacion';

    protected $guarded = ['id'];

    protected $attributes = ['activo' => true];

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'puntos_minimos' => 'integer',
            'porcentaje_descuento' => 'decimal:2',
            'activo' => 'boolean',
        ];
    }

    public function citas()
    {
        return $this->hasMany(Cita::class, 'id_nivel');
    }
}
