<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Compra extends Model
{
    use SoftDeletes;

    protected $fillable = ['numero_factura', 'fecha', 'poseedor_destino_id', 'observaciones', 'user_id', 'motivo_anulacion'];
    protected $casts = ['fecha' => 'date'];

    public function lotes(): HasMany { return $this->hasMany(Lote::class); }
    public function destino(): BelongsTo { return $this->belongsTo(Poseedor::class, 'poseedor_destino_id'); }
}
