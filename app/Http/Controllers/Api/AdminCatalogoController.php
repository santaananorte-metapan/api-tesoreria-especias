<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Bitacora;
use App\Models\Denominacion;
use App\Models\Distrito;
use App\Models\Especie;
use App\Models\Movimiento;
use App\Models\Periodo;
use App\Models\Tarifa;
use App\Services\Tarifas;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

// Catálogos (solo administrador): especies y sus valores, cómo presenta cada distrito cada especie, y tarifas
// con vigencia. Un cambio de tarifa es una fila nueva desde una fecha; nunca toca meses cerrados.
class AdminCatalogoController extends Controller
{
    public function especies(Request $request)
    {
        $this->soloAdmin($request);
        return Especie::with('denominaciones')->orderBy('orden')->get();
    }

    public function guardarEspecie(Request $request, ?Especie $especie = null)
    {
        $this->soloAdmin($request);
        $d = $request->validate([
            'nombre' => [$especie ? 'sometimes' : 'required', 'string', 'max:100', Rule::unique('especies')->ignore($especie?->id)],
            'unidades' => ['sometimes', 'boolean'], 'activa' => ['sometimes', 'boolean'], 'orden' => ['sometimes', 'integer', 'min:0'],
            'descripcion' => ['sometimes', 'nullable', 'string', 'max:500'],
        ], ['nombre.unique' => 'Ya existe una especie con ese nombre.']);
        $antes = $especie?->toArray();
        $especie ? $especie->update($d) : $especie = Especie::create($d);
        Bitacora::registrar($antes ? 'editar' : 'crear', 'especie', $especie->id, $antes, $especie->toArray());
        return $especie->load('denominaciones');
    }

    public function guardarDenominacion(Request $request, ?Denominacion $denominacion = null)
    {
        $this->soloAdmin($request);
        $d = $request->validate([
            'especie_id' => [$denominacion ? 'prohibited' : 'required', 'integer', 'exists:especies,id'],
            'valor' => [$denominacion ? 'prohibited' : 'required', 'numeric', 'min:0', 'max:99999'],
            'descripcion' => ['sometimes', 'nullable', 'string', 'max:150'],
            'activa' => ['sometimes', 'boolean'],
        ], ['valor.prohibited' => 'El valor de una denominación no se cambia; cree otra y desactive esta.']);
        if (!$denominacion && Denominacion::where('especie_id', $d['especie_id'])->where('valor', $d['valor'])->exists()) {
            throw ValidationException::withMessages(['valor' => 'Esa especie ya tiene ese valor.']);
        }
        $antes = $denominacion?->toArray();
        $denominacion ? $denominacion->update($d) : $denominacion = Denominacion::create($d);
        Bitacora::registrar($antes ? 'editar' : 'crear', 'denominacion', $denominacion->id, $antes, $denominacion->toArray());
        return $denominacion;
    }

    // cómo lleva cada distrito cada especie (títulos de libro y reportes, orden, nulas en realizaciones)
    public function configuracion(Request $request, Distrito $distrito)
    {
        $this->soloAdmin($request);
        $config = DB::table('distrito_especie')->where('distrito_id', $distrito->id)->get()->keyBy('especie_id');
        return Especie::orderBy('orden')->get()->map(fn(Especie $e) => [
            'especie_id' => $e->id, 'especie' => $e->nombre, 'usada' => isset($config[$e->id]),
            'activa' => (bool) ($config[$e->id]->activa ?? false), 'orden' => $config[$e->id]->orden ?? null,
            'titulo_libro' => $config[$e->id]->titulo_libro ?? null, 'titulo_reporte' => $config[$e->id]->titulo_reporte ?? null,
            'titulo_realizaciones' => $config[$e->id]->titulo_realizaciones ?? null,
            'nulas_en_realizaciones' => (bool) ($config[$e->id]->nulas_en_realizaciones ?? false),
        ]);
    }

    public function guardarConfiguracion(Request $request, Distrito $distrito, Especie $especie)
    {
        $this->soloAdmin($request);
        $d = $request->validate([
            'activa' => ['sometimes', 'boolean'], 'orden' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'titulo_libro' => ['sometimes', 'nullable', 'string', 'max:150'], 'titulo_reporte' => ['sometimes', 'nullable', 'string', 'max:150'],
            'titulo_realizaciones' => ['sometimes', 'nullable', 'string', 'max:150'], 'nulas_en_realizaciones' => ['sometimes', 'boolean'],
        ]);
        $clave = ['distrito_id' => $distrito->id, 'especie_id' => $especie->id];
        $antes = (array) DB::table('distrito_especie')->where($clave)->first();
        $d['orden'] = $d['orden'] ?? $antes['orden'] ?? 0;
        DB::table('distrito_especie')->updateOrInsert($clave, $d + ['updated_at' => now()] + ($antes ? [] : ['created_at' => now()]));
        Bitacora::registrar('editar', 'distrito_especie', "{$distrito->id}-{$especie->id}", $antes ?: null, $d);
        return $this->configuracion($request, $distrito)->firstWhere('especie_id', $especie->id);
    }

    // tarifa vigente de cada denominación en el distrito (a la fecha indicada) y su historial
    public function tarifas(Request $request, Distrito $distrito)
    {
        $this->soloAdmin($request);
        $fecha = $request->query('fecha') ?: today()->toDateString();
        $historial = Tarifa::where('distrito_id', $distrito->id)->orderByDesc('vigente_desde')->get()->groupBy('denominacion_id');
        return [
            'cerrado_hasta' => $this->cerradoHasta($distrito),
            'filas' => Denominacion::with('especie:id,nombre,orden,unidades')->get()
                ->sortBy(fn($d) => [$d->especie->orden, (float) $d->valor])->values()
                ->map(function (Denominacion $den) use ($historial, $fecha) {
                    $versiones = $historial[$den->id] ?? collect();
                    $vigente = $versiones->first(fn($t) => $t->vigente_desde->toDateString() <= $fecha);
                    return [
                        'denominacion_id' => $den->id, 'especie' => $den->especie->nombre, 'valor' => (float) $den->valor,
                        'activa' => $den->activa,
                        'vigente_desde' => $vigente?->vigente_desde->toDateString(),
                        'precio_costo' => $vigente ? (float) $vigente->precio_costo : null,
                        'precio_venta' => $vigente && $vigente->precio_venta !== null ? (float) $vigente->precio_venta : null,
                        'descripcion' => $vigente?->descripcion, 'orden' => $vigente?->orden,
                        'historial' => $versiones->map(fn($t) => ['vigente_desde' => $t->vigente_desde->toDateString(),
                            'precio_costo' => (float) $t->precio_costo, 'precio_venta' => $t->precio_venta !== null ? (float) $t->precio_venta : null])->values(),
                    ];
                }),
        ];
    }

    // nueva versión de la tarifa desde una fecha; opcionalmente recalcula lo ya registrado en meses abiertos
    public function guardarTarifa(Request $request, Distrito $distrito, Denominacion $denominacion)
    {
        $this->soloAdmin($request);
        $d = $request->validate([
            'vigente_desde' => ['required', 'date_format:Y-m-d'],
            'precio_costo' => ['required', 'numeric', 'min:0', 'max:9999'],
            'precio_venta' => ['nullable', 'numeric', 'min:0', 'max:9999'],
            'descripcion' => ['nullable', 'string', 'max:150'],
            'orden' => ['nullable', 'integer', 'min:0'],
            'recalcular' => ['sometimes', 'boolean'],
        ]);
        $cerrado = $this->cerradoHasta($distrito);
        if ($cerrado && $d['vigente_desde'] <= $cerrado) {
            throw ValidationException::withMessages(['vigente_desde' => 'La vigencia debe empezar después del último mes cerrado ('
                . Carbon::parse($cerrado)->format('d/m/Y') . ').']);
        }

        return DB::transaction(function () use ($d, $distrito, $denominacion) {
            $clave = ['distrito_id' => $distrito->id, 'denominacion_id' => $denominacion->id, 'vigente_desde' => $d['vigente_desde']];
            $antes = Tarifa::where($clave)->first()?->toArray();
            $t = Tarifa::updateOrCreate($clave, [
                'precio_costo' => $d['precio_costo'], 'precio_venta' => $d['precio_venta'] ?? null,
                'descripcion' => $d['descripcion'] ?? null, 'orden' => $d['orden'] ?? 0,
            ]);
            Tarifas::limpiar();

            $recalculados = 0;
            if (!empty($d['recalcular'])) {
                $movs = Movimiento::where('distrito_id', $distrito->id)->where('denominacion_id', $denominacion->id)
                    ->whereIn('tipo', ['realizacion', 'nula'])->where('fecha', '>=', $d['vigente_desde'])->get();
                foreach ($movs as $m) {
                    $vig = Tarifas::vigente($distrito->id, $denominacion->id, $m->fecha->toDateString());
                    $costo = (float) ($vig?->precio_costo ?? 0);
                    $venta = $m->tipo === 'realizacion' && $vig?->precio_venta !== null ? (float) $vig->precio_venta : null;
                    $m->update(['precio_costo' => $costo, 'precio_venta' => $venta,
                        'monto_costo' => Tarifas::milesimas($m->cantidad * $costo),
                        'monto_venta' => $venta ? Tarifas::milesimas($m->cantidad * $venta) : 0]);
                    $recalculados++;
                }
            }
            Bitacora::registrar($antes ? 'editar' : 'crear', 'tarifa', $t->id, $antes, $t->toArray() + ['recalculados' => $recalculados]);
            return ['tarifa' => $t, 'recalculados' => $recalculados];
        });
    }

    // último día del último mes cerrado del distrito (null si no hay)
    private function cerradoHasta(Distrito $distrito): ?string
    {
        $p = Periodo::where('distrito_id', $distrito->id)->where('estado', 'cerrado')->orderByDesc('anio')->orderByDesc('mes')->first();
        return $p ? Carbon::create($p->anio, $p->mes, 1)->endOfMonth()->toDateString() : null;
    }

    private function soloAdmin(Request $request): void
    {
        abort_unless($request->user()->can('sistema.usar'), 403, 'No tiene permiso para modificar los catálogos.');
    }
}
