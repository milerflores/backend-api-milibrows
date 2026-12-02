<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AnulacionCobro extends Model
{
    protected $table = 'anulaciones_cobro';

    protected $primaryKey = 'id_cobro';

    public $incrementing = false;

    protected $guarded = [];

    public const CREATED_AT = 'fecha_creacion';

    public const UPDATED_AT = null;

    public $timestamps = true;

    protected function casts(): array
    {
        return ['fecha_creacion' => 'datetime'];
    }

    public function cobro()
    {
        return $this->belongsTo(Cobro::class, 'id_cobro');
    }

    public function usuario()
    {
        return $this->belongsTo(User::class, 'id_usuario');
    }
}
