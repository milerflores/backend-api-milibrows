<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AutenticacionDosFactores extends Model
{
    protected $table = 'autenticacion_dos_factores';

    protected $primaryKey = 'id_usuario';

    public $incrementing = false;

    protected $guarded = [];

    protected $hidden = ['secreto'];

    public const CREATED_AT = 'fecha_creacion';

    public const UPDATED_AT = null;

    public $timestamps = true;

    protected function casts(): array
    {
        return [
            'fecha_confirmacion' => 'datetime',
            'fecha_generacion_codigos' => 'datetime',
            'fecha_creacion' => 'datetime',
        ];
    }

    public function usuario()
    {
        return $this->belongsTo(User::class, 'id_usuario');
    }

    public function codigosRespaldo()
    {
        return $this->hasMany(CodigoRespaldo::class, 'id_usuario', 'id_usuario');
    }
}
