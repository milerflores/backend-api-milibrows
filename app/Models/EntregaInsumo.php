<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EntregaInsumo extends Model
{
    protected $table = 'entregas_insumos';

    protected $guarded = ['id'];

    public const CREATED_AT = 'fecha_creacion';

    public const UPDATED_AT = null;

    public $timestamps = true;

    protected function casts(): array
    {
        return ['fecha_creacion' => 'datetime'];
    }

    public function empleado()
    {
        return $this->belongsTo(Empleado::class, 'id_empleado');
    }

    public function creador()
    {
        return $this->belongsTo(User::class, 'id_usuario_creador');
    }

    public function asignaciones()
    {
        return $this->hasMany(AsignacionInsumo::class, 'id_entrega');
    }
}
