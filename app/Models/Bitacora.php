<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Bitacora extends Model
{
    protected $table = 'bitacora';
    public const UPDATED_AT = null;
    protected $fillable = ['user_id', 'accion', 'entidad', 'entidad_id', 'antes', 'despues', 'motivo', 'ip'];
    protected $casts = ['antes' => 'array', 'despues' => 'array'];

    // la bitácora solo crece: ningún código puede cambiar ni borrar un registro
    protected static function booted(): void
    {
        static::updating(fn() => throw new \LogicException('La bitácora no se puede modificar.'));
        static::deleting(fn() => throw new \LogicException('La bitácora no se puede borrar.'));
    }

    public function usuario(): BelongsTo { return $this->belongsTo(Administrador::class, 'user_id'); }

    // registra una accion; nunca se modifica ni se borra
    public static function registrar(string $accion, string $entidad, $id, $antes = null, $despues = null, ?string $motivo = null): void
    {
        static::create(['user_id' => auth()->id(), 'accion' => $accion, 'entidad' => $entidad, 'entidad_id' => $id,
            'antes' => $antes, 'despues' => $despues, 'motivo' => $motivo, 'ip' => request()?->ip()]);
    }
}
