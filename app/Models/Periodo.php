<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Periodo extends Model
{
    protected $fillable = ['distrito_id', 'anio', 'mes', 'estado', 'cerrado_por', 'cerrado_en'];
    protected $casts = ['cerrado_en' => 'datetime'];

    public function distrito(): BelongsTo { return $this->belongsTo(Distrito::class); }
    public function cerrado(): bool { return $this->estado === 'cerrado'; }
}
