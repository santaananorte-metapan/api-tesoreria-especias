<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Distrito extends Model
{
    protected $fillable = ['codigo', 'nombre', 'nombre_oficial', 'lugar_firma', 'saldo_por_valor', 'activo'];
    protected $casts = ['saldo_por_valor' => 'boolean', 'activo' => 'boolean'];

    public function poseedores(): HasMany { return $this->hasMany(Poseedor::class)->orderBy('orden'); }
    public function bodega(): HasOne { return $this->hasOne(Poseedor::class)->where('tipo', Poseedor::BODEGA); }
    public function especies(): BelongsToMany
    {
        return $this->belongsToMany(Especie::class, 'distrito_especie')
            ->withPivot(['titulo_libro', 'titulo_reporte', 'orden', 'nulas_en_realizaciones', 'activa'])
            ->orderByPivot('orden');
    }
}
