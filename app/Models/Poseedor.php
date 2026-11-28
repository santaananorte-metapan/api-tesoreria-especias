<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Poseedor extends Model
{
    public const BODEGA = 'bodega';
    public const RECEPTOR = 'receptor';

    protected $table = 'poseedores';
    protected $fillable = ['distrito_id', 'tipo', 'nombre', 'responsable', 'cargo', 'orden', 'activo'];
    protected $casts = ['activo' => 'boolean'];

    public function distrito(): BelongsTo { return $this->belongsTo(Distrito::class); }
}
