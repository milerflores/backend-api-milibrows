<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CierreEstudio extends Model
{
    protected $table = 'cierres_estudio';

    protected $guarded = ['id'];

    public const CREATED_AT = 'fecha_creacion';

    public const UPDATED_AT = null;

    public $timestamps = true;

    protected function casts(): array
    {
        return [
            'fecha' => 'immutable_date:Y-m-d',
            'fecha_creacion' => 'datetime',
        ];
    }
}
