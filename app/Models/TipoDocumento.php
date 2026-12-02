<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TipoDocumento extends Model
{
    protected $table = 'tipos_documento';

    protected $guarded = ['id'];

    protected $attributes = ['activo' => true];

    public $timestamps = false;

    protected function casts(): array
    {
        return ['activo' => 'boolean'];
    }
}
