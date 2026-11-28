<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Movimiento extends Model
{
    use SoftDeletes;

    public const TIPOS = ['ingreso', 'entrega', 'devolucion', 'traslado', 'realizacion', 'nula'];

    protected $fillable = ['fila_uuid', 'orden', 'tipo', 'fecha', 'distrito_id', 'especie_id', 'denominacion_id', 'lote_id',
        'serie', 'del', 'al', 'cantidad', 'origen_id', 'destino_id', 'precio_costo', 'precio_venta', 'monto_venta',
        'monto_costo', 'compra_id', 'acta_id', 'nota', 'version', 'created_by', 'updated_by'];
    protected $casts = ['fecha' => 'date:Y-m-d', 'del' => 'integer', 'al' => 'integer', 'cantidad' => 'integer',
        'monto_venta' => 'float', 'monto_costo' => 'float'];

    public function denominacion(): BelongsTo { return $this->belongsTo(Denominacion::class); }
    public function lote(): BelongsTo { return $this->belongsTo(Lote::class); }
    public function origen(): BelongsTo { return $this->belongsTo(Poseedor::class, 'origen_id'); }
    public function destino(): BelongsTo { return $this->belongsTo(Poseedor::class, 'destino_id'); }
    public function acta(): BelongsTo { return $this->belongsTo(Acta::class); }
}
