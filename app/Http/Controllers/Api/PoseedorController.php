<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Bitacora;
use App\Models\Poseedor;
use App\Services\Existencias;
use App\Services\Rangos;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

// Bodegas, cajas y receptores; y existencias de cada uno.
class PoseedorController extends Controller
{
    public function index(Request $request)
    {
        $permitidos = $request->user()->distritosPermitidos();
        return Poseedor::with('distrito:id,nombre')
            ->when($permitidos !== null, fn($q) => $q->where(fn($w) => $w->whereIn('distrito_id', $permitidos)->orWhereNull('distrito_id')))
            ->orderByRaw('distrito_id is null desc')->orderBy('distrito_id')->orderByRaw("tipo = 'bodega' desc")->orderBy('orden')->orderBy('nombre')
            ->get()->map(fn(Poseedor $p) => $p->only(['id', 'distrito_id', 'tipo', 'nombre', 'responsable', 'cargo', 'orden', 'activo'])
                + ['distrito' => $p->distrito?->nombre]);
    }

    // solo se crean receptores; las bodegas las crea la instalación (una por distrito y la general)
    public function store(Request $request)
    {
        $d = $this->validar($request, null);
        abort_unless($request->user()->puedeEditarDistrito($d['distrito_id'], 'sistema.usar'), 403);
        $p = Poseedor::create($d + ['tipo' => Poseedor::RECEPTOR]);
        Bitacora::registrar('crear', 'poseedor', $p->id, null, $p->toArray());
        return $p;
    }

    public function update(Request $request, Poseedor $poseedor)
    {
        abort_unless($poseedor->distrito_id ? $request->user()->puedeEditarDistrito($poseedor->distrito_id, 'sistema.usar') : $request->user()->can('sistema.usar'), 403);
        $d = $this->validar($request, $poseedor);
        unset($d['distrito_id']);
        $antes = $poseedor->only(array_keys($d));
        $poseedor->update($d);
        Bitacora::registrar('editar', 'poseedor', $poseedor->id, $antes, $d);
        return $poseedor;
    }

    // existencias a hoy de un poseedor, por especie
    public function existencias(Request $request, Poseedor $poseedor)
    {
        $ids = $request->user()->distritosPermitidos();
        abort_unless($ids === null || $poseedor->distrito_id === null || in_array($poseedor->distrito_id, $ids, true), 403);

        $tenencia = Existencias::porPoseedor([$poseedor->id], null, today()->toDateString());
        $lotes = DB::table('lotes')->join('especies', 'especies.id', '=', 'lotes.especie_id')
            ->join('denominaciones', 'denominaciones.id', '=', 'lotes.denominacion_id')
            ->whereIn('lotes.id', array_column($tenencia, 'lote_id'))
            ->get(['lotes.id', 'lotes.serie', 'lotes.especie_id', 'especies.nombre', 'especies.orden', 'denominaciones.valor'])->keyBy('id');

        $porEspecie = [];
        foreach ($tenencia as $t) {
            $l = $lotes[$t['lote_id']];
            foreach ($t['intervalos'] as [$i, $f]) {
                $porEspecie[$l->especie_id]['especie_id'] = $l->especie_id;
                $porEspecie[$l->especie_id]['especie'] = $l->nombre;
                $porEspecie[$l->especie_id]['orden'] = $l->orden;
                $porEspecie[$l->especie_id]['rangos'][] = ['serie' => $l->serie, 'valor' => (float) $l->valor, 'del' => $i, 'al' => $f, 'cantidad' => $f - $i + 1];
            }
        }
        foreach ($porEspecie as &$e) {
            usort($e['rangos'], fn($a, $b) => [$a['valor'], (string) $a['serie'], $a['del']] <=> [$b['valor'], (string) $b['serie'], $b['del']]);
            $e['cantidad'] = array_sum(array_column($e['rangos'], 'cantidad'));
        }
        usort($porEspecie, fn($a, $b) => $a['orden'] <=> $b['orden']);
        return ['poseedor' => $poseedor->only(['id', 'nombre', 'tipo']), 'especies' => array_values($porEspecie)];
    }

    private function validar(Request $request, ?Poseedor $p): array
    {
        return $request->validate([
            'distrito_id' => [$p ? 'sometimes' : 'required', 'integer', 'exists:distritos,id'],
            'nombre' => [$p ? 'sometimes' : 'required', 'string', 'max:100',
                Rule::unique('poseedores')->where('distrito_id', $request->input('distrito_id', $p?->distrito_id))->ignore($p?->id)],
            'responsable' => ['sometimes', 'nullable', 'string', 'max:150'],
            'cargo' => ['sometimes', 'nullable', 'string', 'max:150'],
            'orden' => ['sometimes', 'integer', 'min:0'],
            'activo' => ['sometimes', 'boolean'],
        ], ['nombre.unique' => 'Ya existe un receptor con ese nombre en el distrito.']);
    }
}
