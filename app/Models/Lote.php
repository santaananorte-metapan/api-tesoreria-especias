<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Lote extends Model
{
    protected $fillable = ['compra_id', 'especie_id', 'denominacion_id', 'serie'];

    public function compra(): BelongsTo { return $this->belongsTo(Compra::class); }
    public function especie(): BelongsTo { return $this->belongsTo(Especie::class); }
    public function denominacion(): BelongsTo { return $this->belongsTo(Denominacion::class); }
    public function rangos(): HasMany { return $this->hasMany(LoteRango::class)->orderBy('del'); }
}
