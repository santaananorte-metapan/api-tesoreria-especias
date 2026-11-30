<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// Precio de costo y de venta de una denominación en un distrito, por versiones (vigente_desde).
// orden = posición dentro de su especie en los reportes; en_reporte = sale siempre, aunque no tenga datos.
class Tarifa extends Model
{
    protected $fillable = ['distrito_id', 'denominacion_id', 'vigente_desde', 'precio_costo', 'precio_venta', 'descripcion', 'orden', 'en_reporte'];
    protected $casts = ['vigente_desde' => 'date', 'precio_costo' => 'decimal:4', 'precio_venta' => 'decimal:4', 'en_reporte' => 'boolean'];

    protected static function booted(): void
    {
        // compatibilidad con la carga de catálogos: sin en_reporte explícito, orden 0 = solo cuando tiene datos
        static::creating(function (Tarifa $t) {
            if (! array_key_exists('en_reporte', $t->getAttributes())) $t->en_reporte = ($t->orden ?? 0) > 0;
        });
    }

    public function denominacion(): BelongsTo { return $this->belongsTo(Denominacion::class); }
}
