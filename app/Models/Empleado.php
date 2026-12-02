<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Empleado extends Model
{
    protected $table = 'empleados';

    protected $guarded = ['id'];

    protected $attributes = ['activo' => true, 'admite_reservas' => false];

    protected $hidden = ['imagen_ruta'];

    protected $appends = ['imagen_url'];

    public const CREATED_AT = 'fecha_creacion';

    public const UPDATED_AT = 'fecha_actualizacion';

    public $timestamps = true;

    public function getImagenUrlAttribute(): ?string
    {
        return $this->imagen_ruta
            ? '/api/v1/estilistas/'.$this->id.'/imagen?v='.sha1($this->imagen_ruta)
            : null;
    }

    protected function casts(): array
    {
        return ['activo' => 'boolean', 'admite_reservas' => 'boolean'];
    }

    public function usuario()
    {
        return $this->belongsTo(User::class, 'id_usuario');
    }

    public function horarios()
    {
        return $this->hasMany(HorarioEmpleado::class, 'id_empleado');
    }

    public function ausencias()
    {
        return $this->hasMany(AusenciaEmpleado::class, 'id_empleado')->orderBy('fecha_inicio');
    }

    public function servicios()
    {
        return $this->belongsToMany(Servicio::class, 'servicios_por_empleado', 'id_empleado', 'id_servicio');
    }

    public function serviciosCita()
    {
        return $this->hasMany(ServicioCita::class, 'id_empleado');
    }

    public function entregasInsumos()
    {
        return $this->hasMany(EntregaInsumo::class, 'id_empleado')->orderByDesc('id');
    }

    public function asignaciones()
    {
        return $this->hasManyThrough(
            AsignacionInsumo::class,
            EntregaInsumo::class,
            'id_empleado',
            'id_entrega',
            'id',
            'id'
        );
    }
}
