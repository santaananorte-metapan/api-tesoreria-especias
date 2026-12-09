<?php

namespace App\Services;

use App\Models\Acta;
use App\Models\Bitacora;
use App\Models\Movimiento;
use App\Models\Poseedor;
use App\Models\Administrador;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

// Acta de entrega: una por distrito, receptor y fecha. Se crea sola al registrar la primera entrega
// y toma el siguiente número del año.
final class Actas
{
    public static function vincular(Collection $entregas, Administrador $usuario): ?Acta
    {
        $m = $entregas->first();
        if (!$m || $m->tipo !== 'entrega') return null;

        $acta = Acta::where('distrito_id', $m->distrito_id)->where('receptor_id', $m->destino_id)
            ->whereDate('fecha', $m->fecha)->first();
        if (!$acta) {
            $anio = (int) $m->fecha->format('Y');
            $receptor = Poseedor::find($m->destino_id);
            $acta = Acta::create([
                'anio' => $anio,
                'numero' => (int) DB::table('actas')->where('anio', $anio)->lockForUpdate()->max('numero') + 1,
                'fecha' => $m->fecha, 'distrito_id' => $m->distrito_id, 'receptor_id' => $receptor->id,
                'recibe_nombre' => $receptor->responsable ?: $receptor->nombre, 'recibe_cargo' => $receptor->cargo,
                'entrega_nombre' => $usuario->nombre, 'user_id' => $usuario->id,
            ]);
            Bitacora::registrar('crear', 'acta', $acta->id, null, $acta->only(['anio', 'numero', 'fecha', 'distrito_id', 'receptor_id', 'recibe_nombre']));
        }
        Movimiento::whereIn('id', $entregas->pluck('id'))->update(['acta_id' => $acta->id]);
        self::limpiar();
        return $acta;
    }

    // un acta sin entregas vigentes que nunca se imprimió se elimina
    public static function limpiar(): void
    {
        $vacias = Acta::whereNull('impresa_en')
            ->whereNotExists(fn($q) => $q->select(DB::raw(1))->from('movimientos')
                ->whereColumn('movimientos.acta_id', 'actas.id')->whereNull('movimientos.deleted_at'))
            ->pluck('id');
        if ($vacias->isEmpty()) return;
        // los movimientos revertidos que apuntaban a ella la sueltan (la bitácora conserva la historia)
        Movimiento::withTrashed()->whereIn('acta_id', $vacias)->update(['acta_id' => null]);
        foreach (Acta::whereIn('id', $vacias)->get() as $acta) {
            Bitacora::registrar('eliminar', 'acta', $acta->id, $acta->only(['anio', 'numero', 'fecha', 'distrito_id', 'receptor_id', 'recibe_nombre']), null,
                'Se quitaron todas sus entregas antes de imprimirla');
        }
        Acta::whereIn('id', $vacias)->delete();
    }
}
