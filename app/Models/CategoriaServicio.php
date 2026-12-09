<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CategoriaServicio extends Model
{
    protected $table = 'categorias_servicio';

    protected $guarded = ['id'];

    protected $attributes = ['orden' => 0];

    public $timestamps = false;

    public function servicios(): HasMany
    {
        return $this->hasMany(Servicio::class, 'id_categoria');
    }

    public function scopeOrdenadas(Builder $q): Builder
    {
        return $q->orderBy('orden')->orderBy('nombre');
    }

    protected function casts(): array
    {
        return ['orden' => 'integer'];
    }
}
