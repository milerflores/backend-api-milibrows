<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class HorarioEmpleado extends Model
{
    protected $table = 'horarios_empleados';

    protected $guarded = ['id'];

    public $timestamps = false;

    protected function casts(): array
    {
        return ['dia_semana' => 'integer'];
    }

    public function empleado()
    {
        return $this->belongsTo(Empleado::class, 'id_empleado');
    }
}
