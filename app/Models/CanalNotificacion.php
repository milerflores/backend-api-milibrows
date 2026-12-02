<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CanalNotificacion extends Model
{
    protected $table = 'canales_notificacion';

    protected $guarded = ['id'];

    protected $attributes = ['activo' => true];

    public $timestamps = false;

    protected function casts(): array
    {
        return ['activo' => 'boolean'];
    }
}
