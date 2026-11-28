<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Especie extends Model
{
    protected $table = 'especies';
    protected $fillable = ['nombre', 'descripcion', 'unidades', 'orden', 'activa'];
    protected $casts = ['unidades' => 'boolean', 'activa' => 'boolean'];

    public function denominaciones(): HasMany { return $this->hasMany(Denominacion::class)->orderBy('valor'); }
}
