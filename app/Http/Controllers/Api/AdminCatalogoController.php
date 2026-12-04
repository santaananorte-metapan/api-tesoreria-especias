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
        $usadas = $this->denominacionesUsadas();
        return Especie::with('denominaciones')->orderBy('orden')->get()->each(function (Especie $e) use ($usadas) {
            $e->denominaciones->each(fn(Denominacion $d) => $d->setAttribute('usada', isset($usadas[$d->id])));
            $e->setAttribute('usada', $this->especieUsada($e));
        });
    }

    // valores con especies compradas (lotes): esos ya no cambian ni se borran, solo se desactivan
    private function denominacionesUsadas(): array
    {
        return array_flip(DB::table('lotes')->distinct()->pluck('denominacion_id')->all());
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

    // una especie está en uso si tiene compras (lotes, de ahí salen movimientos y saldos) o filas escritas en la hoja de cuadre
    private function especieUsada(Especie $especie): bool
    {
        return DB::table('lotes')->where('especie_id', $especie->id)->exists()
            || DB::table('movimientos')->where('especie_id', $especie->id)->exists()
            || DB::table('borradores')->where('hoja', 'like', '%-' . $especie->id)->exists();
    }

    // borra una especie que nunca se usó; con ella se van sus valores, sus tarifas y su configuración por distrito
    public function eliminarEspecie(Request $request, Especie $especie)
    {
        $this->soloAdmin($request);
        if ($this->especieUsada($especie)) {
            throw ValidationException::withMessages(['especie' => 'Esta especie ya está en uso (compras o movimientos): no se borra, solo se desactiva.']);
        }
        DB::transaction(function () use ($especie) {
            $antes = $especie->load('denominaciones')->toArray();
            $ids = $especie->denominaciones->pluck('id');
            Tarifa::whereIn('denominacion_id', $ids)->delete();
            Denominacion::whereIn('id', $ids)->delete();
            DB::table('distrito_especie')->where('especie_id', $especie->id)->delete();
            $especie->delete();
            Bitacora::registrar('eliminar', 'especie', $antes['id'], $antes, null);
        });
        Tarifas::limpiar();
        return ['message' => 'Especie borrada.'];
    }

    // orden general de las especies (se arrastra en «1. Especies y valores»): ids en el orden nuevo
    public function ordenEspecies(Request $request)
    {
        $this->soloAdmin($request);
        $d = $request->validate(['ids' => ['required', 'array', 'max:500'], 'ids.*' => ['integer', 'distinct', 'exists:especies,id']]);
        DB::transaction(function () use ($d) {
            foreach ($d['ids'] as $i => $id) Especie::whereKey($id)->update(['orden' => $i + 1]);
            Bitacora::registrar('editar', 'orden_especies', null, null, $d['ids']);
        });
        return ['message' => 'Orden guardado.'];
    }

    public function guardarDenominacion(Request $request, ?Denominacion $denominacion = null)
    {
        $this->soloAdmin($request);
        $d = $request->validate([
            'especie_id' => [$denominacion ? 'prohibited' : 'required', 'integer', 'exists:especies,id'],
            'valor' => [$denominacion ? 'sometimes' : 'required', 'numeric', 'min:0', 'max:99999'],
            'descripcion' => ['sometimes', 'nullable', 'string', 'max:150'],
            'activa' => ['sometimes', 'boolean'],
        ]);
        if ($denominacion && array_key_exists('valor', $d) && (float) $d['valor'] !== (float) $denominacion->valor
            && isset($this->denominacionesUsadas()[$denominacion->id])) {
            throw ValidationException::withMessages(['valor' => 'Este valor ya tiene especies compradas: no se cambia. Agregue el valor nuevo y desactive este.']);
        }
        $especieId = $d['especie_id'] ?? $denominacion?->especie_id;
        if (array_key_exists('valor', $d) && Denominacion::where('especie_id', $especieId)->where('valor', $d['valor'])
            ->when($denominacion, fn($q) => $q->whereKeyNot($denominacion->id))->exists()) {
            throw ValidationException::withMessages(['valor' => 'Esa especie ya tiene ese valor.']);
        }
        $antes = $denominacion?->toArray();
        $denominacion ? $denominacion->update($d) : $denominacion = Denominacion::create($d);
        Bitacora::registrar($antes ? 'editar' : 'crear', 'denominacion', $denominacion->id, $antes, $denominacion->toArray());
        return $denominacion;
    }

    // borra un valor que nunca se usó (sin compras); con él se van sus tarifas en todos los distritos
    public function eliminarDenominacion(Request $request, Denominacion $denominacion)
    {
        $this->soloAdmin($request);
        if (isset($this->denominacionesUsadas()[$denominacion->id])) {
            throw ValidationException::withMessages(['valor' => 'Este valor ya tiene especies compradas: no se borra, solo se desactiva.']);
        }
        DB::transaction(function () use ($denominacion) {
            $antes = $denominacion->toArray();
            Tarifa::where('denominacion_id', $denominacion->id)->delete();
            $denominacion->delete();
            Bitacora::registrar('eliminar', 'denominacion', $antes['id'], $antes, null);
        });
        Tarifas::limpiar();
        return ['message' => 'Valor borrado.'];
    }

    // cómo lleva cada distrito cada especie (títulos de libro y reportes, orden, nulas en realizaciones)
    public function configuracion(Request $request, Distrito $distrito)
    {
        $this->soloAdmin($request);
        $config = DB::table('distrito_especie')->where('distrito_id', $distrito->id)->get()->keyBy('especie_id');
        // primero las que maneja el distrito en su orden; después las demás en el orden general
        return Especie::orderBy('orden')->get()
            ->sortBy(fn(Especie $e) => [($config[$e->id]->activa ?? false) ? 0 : 1, $config[$e->id]->orden ?? 900, $e->orden])->values()
            ->map(fn(Especie $e) => [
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

    // orden de las especies en el distrito (se arrastra en «2. Especies por distrito»): ids en el orden nuevo.
    // Una especie sin configuración en el distrito se agrega sin manejarla (activa = false).
    public function ordenConfiguracion(Request $request, Distrito $distrito)
    {
        $this->soloAdmin($request);
        $d = $request->validate(['ids' => ['required', 'array', 'max:500'], 'ids.*' => ['integer', 'distinct', 'exists:especies,id']]);
        DB::transaction(function () use ($d, $distrito) {
            foreach ($d['ids'] as $i => $id) {
                $clave = ['distrito_id' => $distrito->id, 'especie_id' => $id];
                if (DB::table('distrito_especie')->where($clave)->exists()) {
                    DB::table('distrito_especie')->where($clave)->update(['orden' => $i + 1, 'updated_at' => now()]);
                } else {
                    DB::table('distrito_especie')->insert($clave + ['activa' => false, 'orden' => $i + 1, 'created_at' => now(), 'updated_at' => now()]);
                }
            }
            Bitacora::registrar('editar', 'orden_distrito_especie', $distrito->id, null, $d['ids']);
        });
        return ['message' => 'Orden guardado.'];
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
                ->map(function (Denominacion $den) use ($historial, $fecha) {
                    $versiones = $historial[$den->id] ?? collect();
                    $vigente = $versiones->first(fn($t) => $t->vigente_desde->toDateString() <= $fecha) ?? $versiones->last();
                    return [
                        'especie_id' => $den->especie_id, '_orden_especie' => $den->especie->orden,
                        'denominacion_id' => $den->id, 'especie' => $den->especie->nombre, 'valor' => (float) $den->valor,
                        'activa' => $den->activa,
                        'vigente_desde' => $vigente?->vigente_desde->toDateString(),
                        'precio_costo' => $vigente ? (float) $vigente->precio_costo : null,
                        'precio_venta' => $vigente && $vigente->precio_venta !== null ? (float) $vigente->precio_venta : null,
                        'descripcion' => $vigente?->descripcion, 'orden' => $vigente?->orden, 'en_reporte' => (bool) ($vigente?->en_reporte ?? false),
                        'historial' => $versiones->map(fn($t) => ['vigente_desde' => $t->vigente_desde->toDateString(),
                            'precio_costo' => (float) $t->precio_costo, 'precio_venta' => $t->precio_venta !== null ? (float) $t->precio_venta : null])->values(),
                    ];
                })
                // por especie y, dentro de ella, en la posición elegida (las que aún no tienen tarifa, al final por valor)
                ->sortBy(fn($f) => [$f['_orden_especie'], $f['especie_id'], $f['orden'] ?? 900, $f['valor']])
                ->map(fn($f) => collect($f)->except('_orden_especie')->all())->values(),
        ];
    }

    // posición de cada valor dentro de su especie y si sale siempre en los reportes. Aplica a todas las versiones
    // de la tarifa (no crea una versión nueva ni cambia precios).
    public function ordenTarifas(Request $request, Distrito $distrito)
    {
        $this->soloAdmin($request);
        $d = $request->validate([
            'filas' => ['required', 'array', 'max:200'],
            'filas.*.denominacion_id' => ['required', 'integer', 'exists:denominaciones,id'],
            'filas.*.orden' => ['required', 'integer', 'min:1', 'max:999'],
            'filas.*.en_reporte' => ['required', 'boolean'],
        ]);
        DB::transaction(function () use ($d, $distrito) {
            foreach ($d['filas'] as $f) {
                Tarifa::where(['distrito_id' => $distrito->id, 'denominacion_id' => $f['denominacion_id']])
                    ->update(['orden' => $f['orden'], 'en_reporte' => $f['en_reporte']]);
            }
            Bitacora::registrar('editar', 'orden_tarifas', $distrito->id, null, $d['filas']);
        });
        Tarifas::limpiar();
        return ['message' => 'Orden guardado.'];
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
            // la posición y «en reportes» se conservan de la versión anterior (se cambian arrastrando, sin crear versiones);
            // un valor nuevo va al final de su especie y sale en los reportes
            $previa = Tarifa::where(['distrito_id' => $distrito->id, 'denominacion_id' => $denominacion->id])->orderByDesc('vigente_desde')->first();
            $orden = $previa?->orden ?? 1 + (int) Tarifa::where('distrito_id', $distrito->id)
                ->whereIn('denominacion_id', Denominacion::where('especie_id', $denominacion->especie_id)->select('id'))->max('orden');
            $t = Tarifa::updateOrCreate($clave, [
                'precio_costo' => $d['precio_costo'], 'precio_venta' => $d['precio_venta'] ?? null,
                'descripcion' => $d['descripcion'] ?? null, 'orden' => $orden, 'en_reporte' => $previa?->en_reporte ?? true,
            ]);
            Tarifas::limpiar();

            $recalculados = !empty($d['recalcular']) ? $this->recalcular($distrito, $denominacion, $d['vigente_desde']) : 0;
            Bitacora::registrar($antes ? 'editar' : 'crear', 'tarifa', $t->id, $antes, $t->toArray() + ['recalculados' => $recalculados]);
            return ['tarifa' => $t, 'recalculados' => $recalculados];
        });
    }

    // cambia la fecha desde la que rige la versión más reciente de una tarifa (p. ej. se guardó con la fecha de hoy
    // y debía regir desde el mes anterior). No toca precios; con «recalcular» se recalcula desde la fecha más antigua.
    // Si la fecha nueva alcanza versiones anteriores (en meses abiertos), esta versión las reemplaza.
    public function moverVigencia(Request $request, Distrito $distrito, Denominacion $denominacion)
    {
        $this->soloAdmin($request);
        $d = $request->validate([
            'desde' => ['required', 'date_format:Y-m-d'],
            'nueva' => ['required', 'date_format:Y-m-d'],
            'recalcular' => ['sometimes', 'boolean'],
        ]);
        $versiones = Tarifa::where(['distrito_id' => $distrito->id, 'denominacion_id' => $denominacion->id])->orderByDesc('vigente_desde')->get();
        $ultima = $versiones->first();
        if (!$ultima || $ultima->vigente_desde->toDateString() !== $d['desde']) {
            throw ValidationException::withMessages(['nueva' => 'Solo se cambia la fecha de la versión más reciente de la tarifa.']);
        }
        $fmt = fn(string $f) => Carbon::parse($f)->format('d/m/Y');
        $cerrado = $this->cerradoHasta($distrito);
        if ($cerrado && min($d['desde'], $d['nueva']) <= $cerrado) {
            throw ValidationException::withMessages(['nueva' => 'Las fechas deben ser posteriores al último mes cerrado (' . $fmt($cerrado) . ').']);
        }
        if ($d['nueva'] === $d['desde']) return ['tarifa' => $ultima, 'recalculados' => 0, 'reemplazadas' => 0];
        // versiones que quedan entre la fecha nueva y la actual: esta versión rige ahora en su lugar
        $tapadas = $versiones->slice(1)->filter(fn($t) => $t->vigente_desde->toDateString() >= $d['nueva']);

        return DB::transaction(function () use ($d, $distrito, $denominacion, $ultima, $tapadas) {
            $antes = $ultima->toArray() + ['reemplazadas' => $tapadas->map->toArray()->values()->all()];
            Tarifa::whereKey($tapadas->modelKeys())->delete();
            $ultima->update(['vigente_desde' => $d['nueva']]);
            Tarifas::limpiar();
            $recalculados = !empty($d['recalcular']) ? $this->recalcular($distrito, $denominacion, min($d['desde'], $d['nueva'])) : 0;
            Bitacora::registrar('editar', 'tarifa', $ultima->id, $antes, $ultima->fresh()->toArray() + ['recalculados' => $recalculados]);
            return ['tarifa' => $ultima, 'recalculados' => $recalculados, 'reemplazadas' => $tapadas->count()];
        });
    }

    // vuelve a poner costo y venta, según la tarifa vigente en su fecha, a lo registrado desde una fecha (meses abiertos)
    private function recalcular(Distrito $distrito, Denominacion $denominacion, string $desde): int
    {
        $cerrado = $this->cerradoHasta($distrito);
        $movs = Movimiento::where('distrito_id', $distrito->id)->where('denominacion_id', $denominacion->id)
            ->whereIn('tipo', ['realizacion', 'nula'])->where('fecha', '>=', $desde)
            ->when($cerrado, fn($q) => $q->where('fecha', '>', $cerrado))->get();
        foreach ($movs as $m) {
            $vig = Tarifas::vigente($distrito->id, $denominacion->id, $m->fecha->toDateString());
            $costo = (float) ($vig?->precio_costo ?? 0);
            $venta = $m->tipo === 'realizacion' && $vig?->precio_venta !== null ? (float) $vig->precio_venta : null;
            $m->update(['precio_costo' => $costo, 'precio_venta' => $venta,
                'monto_costo' => Tarifas::milesimas($m->cantidad * $costo),
                'monto_venta' => $venta ? Tarifas::milesimas($m->cantidad * $venta) : 0]);
        }
        return $movs->count();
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
