<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Distrito;
use App\Models\Especie;
use Illuminate\Http\Request;

// Catálogos que necesita la interfaz: distritos visibles con sus poseedores y especies.
class CatalogoController extends Controller
{
    public function index(Request $request)
    {
        $permitidos = $request->user()->distritosPermitidos();

        $distritos = Distrito::with(['poseedores' => fn($q) => $q->where('activo', true)])
            ->with(['especies' => fn($q) => $q->wherePivot('activa', true)])
            ->where('activo', true)
            ->when($permitidos !== null, fn($q) => $q->whereIn('id', $permitidos))
            ->orderBy('codigo')->get()
            ->map(fn(Distrito $d) => [
                'id' => $d->id, 'codigo' => $d->codigo, 'nombre' => $d->nombre,
                'poseedores' => $d->poseedores->map->only(['id', 'tipo', 'nombre', 'responsable', 'cargo'])->values(),
                'especies' => $d->especies->pluck('id'),
            ]);

        $especies = Especie::with('denominaciones:id,especie_id,valor,descripcion')->where('activa', true)
            ->orderBy('orden')->get(['id', 'nombre', 'unidades']);

        return ['distritos' => $distritos, 'especies' => $especies];
    }
}
