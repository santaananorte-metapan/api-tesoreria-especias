<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Borrador;
use App\Models\Movimiento;
use App\Models\Poseedor;
use App\Services\Actas;
use App\Services\HojaCuadre;
use App\Services\RegistroMovimientos;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

// Grillas de entregas/devoluciones (por distrito) y traslados entre bodegas, con guardado automático por fila.
class MovimientoController extends Controller
{
    private const GRUPOS = ['entregas' => ['entrega', 'devolucion'], 'traslados' => ['traslado']];

    public function index(Request $request)
    {
        $d = $request->validate([
            'grupo' => ['required', 'in:entregas,traslados'],
            'distrito_id' => ['required_if:grupo,entregas', 'nullable', 'integer', 'exists:distritos,id'],
            'anio' => ['required', 'integer', 'between:2000,2100'],
            'mes' => ['required', 'integer', 'between:1,12'],
        ]);
        $usuario = $request->user();
        $permitidos = $usuario->distritosPermitidos();
        $distritoId = $d['grupo'] === 'entregas' ? (int) $d['distrito_id'] : null;
        if ($distritoId) abort_unless($permitidos === null || in_array($distritoId, $permitidos, true), 403);
        [$desde, $hasta] = HojaCuadre::limites($d['anio'], $d['mes']);

        $movs = Movimiento::with('acta:id,numero,anio')->whereIn('tipo', self::GRUPOS[$d['grupo']])
            ->whereBetween('fecha', [$desde, $hasta])
            ->when($distritoId, fn($q) => $q->where('distrito_id', $distritoId))
            ->when(!$distritoId && $permitidos !== null, fn($q) => $q->where(fn($w) => $w->whereIn('distrito_id', $permitidos)
                ->orWhereHas('destino', fn($p) => $p->whereIn('distrito_id', $permitidos))))
            ->get();

        // entregas de un distrito con el mes cerrado: solo lectura
        $cerrado = $distritoId && HojaCuadre::periodo($distritoId, $d['anio'], $d['mes'])->cerrado();

        return [
            'fecha_defecto' => max($desde, min($hasta, today()->toDateString())),
            'cerrado' => (bool) $cerrado,
            'puede_editar' => !$cerrado && ($distritoId ? $usuario->puedeEditarDistrito($distritoId, $this->permiso($d['grupo'])) : $usuario->can($this->permiso($d['grupo']))),
            'filas' => array_merge(self::agrupar($movs), self::borradores($this->clave($d['grupo'], $distritoId, $d['anio'], $d['mes']))),
        ];
    }

    public function guardar(Request $request, string $uuid)
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $uuid), 422, 'Identificador de fila no válido.');
        $d = $request->validate([
            'grupo' => ['required', 'in:entregas,traslados'],
            'anio' => ['required', 'integer'], 'mes' => ['required', 'integer', 'between:1,12'],
            'tipo' => ['required', 'in:entrega,devolucion,traslado'],
            'distrito_id' => ['nullable', 'integer', 'exists:distritos,id'],
            'especie_id' => ['nullable', 'integer', 'exists:especies,id'],
            'serie' => ['nullable', 'string', 'max:10'],
            'del' => ['nullable', 'integer', 'min:1', 'max:999999999'],
            'al' => ['nullable', 'integer', 'min:1', 'max:999999999'],
            'fecha' => ['nullable', 'date_format:Y-m-d'],
            'origen_id' => ['nullable', 'integer', 'exists:poseedores,id'],
            'destino_id' => ['nullable', 'integer', 'exists:poseedores,id'],
            'nota' => ['nullable', 'string', 'max:255'],
            'orden' => ['nullable', 'numeric'],
            'version' => ['nullable', 'integer'],
        ]);
        abort_unless(in_array($d['tipo'], self::GRUPOS[$d['grupo']], true), 422, 'Tipo no válido para esta grilla.');
        [$desde, $hasta] = HojaCuadre::limites($d['anio'], $d['mes']);
        $d['fecha'] ??= min($hasta, today()->toDateString());

        // distrito dueño del registro: el de la grilla, o en traslados el de origen (o destino si sale de la bodega general)
        if ($d['tipo'] === 'traslado') {
            $origen = isset($d['origen_id']) ? Poseedor::find($d['origen_id']) : null;
            $destino = isset($d['destino_id']) ? Poseedor::find($d['destino_id']) : null;
            $d['distrito_id'] = $origen?->distrito_id ?? $destino?->distrito_id;
            $general = ($origen && !$origen->distrito_id) || ($destino && !$destino->distrito_id);
            abort_if($general && !$request->user()->can('sistema.usar'), 403, 'No tiene permiso para mover especies de la bodega general.');
        }
        $clave = $this->clave($d['grupo'], $d['grupo'] === 'entregas' ? ($d['distrito_id'] ?? null) : null, $d['anio'], $d['mes']);
        if (!empty($d['distrito_id'])) {
            abort_unless($request->user()->puedeEditarDistrito((int) $d['distrito_id'], $this->permiso($d['grupo'])), 403, 'No puede registrar en este distrito.');
        } else {
            abort_unless($request->user()->can($this->permiso($d['grupo'])), 403);
        }

        $guardada = Movimiento::where('fila_uuid', $uuid)->exists();
        $faltan = !isset($d['del'], $d['al'], $d['especie_id'], $d['distrito_id'])
            || ($d['tipo'] !== 'devolucion' && empty($d['destino_id']))
            || ($d['tipo'] === 'devolucion' && empty($d['origen_id']));
        if ($faltan) {
            if ($guardada) return $this->rechazo($uuid, ['del' => ['Complete la fila; la versión guardada no se modificó.']], null);
            $this->borrador($request, $uuid, $clave, $d, null);
            return ['fila' => $this->fila($uuid, $clave)];
        }

        try {
            if ($d['al'] < $d['del']) throw ValidationException::withMessages(['al' => 'El número Al debe ser mayor o igual que Del.']);
            if ($d['fecha'] < $desde || $d['fecha'] > $hasta) throw ValidationException::withMessages(['fecha' => 'La fecha debe estar dentro del mes.']);
            $creados = RegistroMovimientos::guardarFila($d + ['fila_uuid' => $uuid], $request->user());
            if ($d['tipo'] === 'entrega') Actas::vincular($creados, $request->user());
            else Actas::limpiar();
        } catch (ValidationException $e) {
            if (!$guardada) $this->borrador($request, $uuid, $clave, $d, collect($e->errors())->flatten()->first());
            return $this->rechazo($uuid, $e->errors(), $guardada ? null : $this->fila($uuid, $clave));
        }

        return ['fila' => $this->fila($uuid, $clave)];
    }

    public function eliminar(Request $request, string $uuid)
    {
        $mov = Movimiento::where('fila_uuid', $uuid)->first();
        if ($mov) {
            $permiso = $mov->tipo === 'traslado' ? 'sistema.usar' : 'sistema.usar';
            abort_unless($mov->distrito_id ? $request->user()->puedeEditarDistrito($mov->distrito_id, $permiso) : $request->user()->can('sistema.usar'), 403);
            abort_unless(in_array($mov->tipo, ['entrega', 'devolucion', 'traslado'], true), 422);
        }
        $version = $request->query('version');
        RegistroMovimientos::eliminarFila($uuid, $version !== null ? (int) $version : null, $request->user(), $request->query('motivo'));
        Actas::limpiar();
        return response()->json(['ok' => true]);
    }

    // permiso para registrar en la grilla
    private function permiso(string $grupo): string
    {
        return $grupo === 'traslados' ? 'sistema.usar' : 'sistema.usar';
    }

    private function clave(string $grupo, ?int $distritoId, int $anio, int $mes): string
    {
        return sprintf('mov-%s-%d-%04d-%02d', $grupo, $distritoId ?? 0, $anio, $mes);
    }

    private function fila(string $uuid, string $clave): ?array
    {
        $movs = Movimiento::with('acta:id,numero,anio')->where('fila_uuid', $uuid)->get();
        return $movs->isNotEmpty() ? (self::agrupar($movs)[0] ?? null) : (self::borradores($clave, $uuid)[0] ?? null);
    }

    public static function agrupar(Collection $movs): array
    {
        $filas = [];
        foreach ($movs->groupBy('fila_uuid') as $uuid => $partes) {
            $p = $partes->sortBy('del')->first();
            $filas[] = [
                'uuid' => $uuid, 'estado' => 'guardada', 'error' => null, 'tipo' => $p->tipo,
                'distrito_id' => $p->distrito_id, 'especie_id' => $p->especie_id, 'serie' => $p->serie,
                'del' => $partes->min('del'), 'al' => $partes->max('al'), 'cantidad' => $partes->sum('cantidad'),
                'fecha' => $p->fecha->toDateString(), 'origen_id' => $p->origen_id, 'destino_id' => $p->destino_id,
                'acta_id' => $p->acta_id, 'acta' => $p->acta ? "{$p->acta->numero}/{$p->acta->anio}" : null,
                'nota' => $p->nota, 'orden' => $p->orden, 'version' => (int) $partes->max('version'),
            ];
        }
        usort($filas, fn($a, $b) => [$a['fecha'], $a['orden'] ?? PHP_FLOAT_MAX, $a['del']] <=> [$b['fecha'], $b['orden'] ?? PHP_FLOAT_MAX, $b['del']]);
        return $filas;
    }

    private static function borradores(string $clave, ?string $uuid = null): array
    {
        return Borrador::where('hoja', $clave)->when($uuid, fn($q) => $q->whereKey($uuid))->get()
            ->map(fn(Borrador $b) => array_merge(['tipo' => null, 'distrito_id' => null, 'especie_id' => null, 'serie' => null,
                'del' => null, 'al' => null, 'fecha' => null, 'origen_id' => null, 'destino_id' => null, 'nota' => null], $b->datos, [
                'uuid' => $b->fila_uuid, 'estado' => $b->error ? 'error' : 'borrador', 'error' => $b->error,
                'cantidad' => null, 'acta_id' => null, 'acta' => null, 'orden' => $b->orden, 'version' => $b->version,
            ]))->all();
    }

    private function borrador(Request $request, string $uuid, string $clave, array $d, ?string $error): void
    {
        $previo = Borrador::find($uuid);
        Borrador::updateOrCreate(['fila_uuid' => $uuid], [
            'hoja' => $clave, 'orden' => $d['orden'] ?? null, 'error' => $error,
            'datos' => array_intersect_key($d, array_flip(['tipo', 'distrito_id', 'especie_id', 'serie', 'del', 'al', 'fecha', 'origen_id', 'destino_id', 'nota'])),
            'version' => ($previo?->version ?? 0) + 1, 'user_id' => $request->user()->id,
        ]);
    }

    private function rechazo(string $uuid, array $errores, ?array $fila)
    {
        return response()->json(['message' => collect($errores)->flatten()->first(), 'errors' => $errores, 'uuid' => $uuid, 'fila' => $fila], 422);
    }
}
