<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class NotaServicio extends Model
{
    protected $table = 'notas_servicio';

    protected $primaryKey = 'id_servicio_cita';

    public $incrementing = false;

    protected $guarded = [];

    public const CREATED_AT = 'fecha_creacion';

    public const UPDATED_AT = 'fecha_actualizacion';

    public $timestamps = true;

    public function servicioCita()
    {
        return $this->belongsTo(ServicioCita::class, 'id_servicio_cita');
    }
}
