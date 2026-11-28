<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Tarifa extends Model
{
    protected $fillable = ['distrito_id', 'denominacion_id', 'vigente_desde', 'precio_costo', 'precio_venta', 'descripcion', 'orden'];
    protected $casts = ['vigente_desde' => 'date', 'precio_costo' => 'decimal:4', 'precio_venta' => 'decimal:4'];

    public function denominacion(): BelongsTo { return $this->belongsTo(Denominacion::class); }
}
