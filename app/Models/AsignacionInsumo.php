<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AsignacionInsumo extends Model
{
    protected $table = 'asignaciones_insumos';

    protected $primaryKey = 'id_movimiento';

    public $incrementing = false;

    protected $guarded = [];

    protected $attributes = ['estado' => 'en_uso'];

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'fecha_cierre' => 'datetime',
        ];
    }

    public function movimientoSalida()
    {
        return $this->belongsTo(MovimientoInventario::class, 'id_movimiento');
    }

    public function movimientoDevolucion()
    {
        return $this->belongsTo(MovimientoInventario::class, 'id_movimiento_devolucion');
    }

    public function entrega()
    {
        return $this->belongsTo(EntregaInsumo::class, 'id_entrega');
    }
}
