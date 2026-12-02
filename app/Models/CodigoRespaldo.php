<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CodigoRespaldo extends Model
{
    protected $table = 'codigos_respaldo';

    protected $guarded = ['id'];

    protected $hidden = ['codigo_hash'];

    public $timestamps = false;

    protected function casts(): array
    {
        return ['fecha_uso' => 'datetime'];
    }

    public function autenticacionDosFactores()
    {
        return $this->belongsTo(AutenticacionDosFactores::class, 'id_usuario', 'id_usuario');
    }
}
