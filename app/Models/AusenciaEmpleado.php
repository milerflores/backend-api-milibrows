<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AusenciaEmpleado extends Model
{
    protected $table = 'ausencias_empleados';

    protected $guarded = ['id'];

    public const CREATED_AT = 'fecha_creacion';

    public const UPDATED_AT = null;

    public $timestamps = true;

    protected function casts(): array
    {
        return [
            'fecha_inicio' => 'immutable_datetime',
            'fecha_fin' => 'immutable_datetime',
            'fecha_creacion' => 'datetime',
        ];
    }

    public function empleado()
    {
        return $this->belongsTo(Empleado::class, 'id_empleado');
    }
}
