<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Acta extends Model
{
    protected $fillable = ['anio', 'numero', 'fecha', 'distrito_id', 'receptor_id', 'recibe_nombre', 'recibe_cargo',
        'recibe_dui', 'entrega_nombre', 'comentarios', 'user_id', 'impresa_en'];
    protected $casts = ['fecha' => 'date', 'impresa_en' => 'datetime'];

    public function movimientos(): HasMany { return $this->hasMany(Movimiento::class); }
    public function distrito(): BelongsTo { return $this->belongsTo(Distrito::class); }
    public function receptor(): BelongsTo { return $this->belongsTo(Poseedor::class, 'receptor_id'); }
}
