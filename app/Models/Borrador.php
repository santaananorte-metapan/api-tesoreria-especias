<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Borrador extends Model
{
    protected $table = 'borradores';
    protected $primaryKey = 'fila_uuid';
    public $incrementing = false;
    protected $keyType = 'string';
    protected $fillable = ['fila_uuid', 'hoja', 'orden', 'datos', 'error', 'version', 'user_id'];
    protected $casts = ['datos' => 'array'];
}
