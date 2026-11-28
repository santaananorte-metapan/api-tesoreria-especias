<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Denominacion extends Model
{
    protected $table = 'denominaciones';
    protected $fillable = ['especie_id', 'valor', 'descripcion', 'activa'];
    protected $casts = ['valor' => 'decimal:2', 'activa' => 'boolean'];

    public function especie(): BelongsTo { return $this->belongsTo(Especie::class); }
}
