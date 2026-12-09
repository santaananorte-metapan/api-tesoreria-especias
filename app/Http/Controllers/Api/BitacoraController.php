<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Administrador;
use App\Models\Bitacora;
use Illuminate\Http\Request;

// Bitácora: quién hizo qué y cuándo. Solo lectura, para el permiso seguridad.gestionar (en la ruta).
class BitacoraController extends Controller
{
    public function index(Request $request)
    {
        $d = $request->validate([
            'user_id' => ['nullable', 'integer'],
            'accion' => ['nullable', 'string', 'max:30'],
            'entidad' => ['nullable', 'string', 'max:50'],
            'desde' => ['nullable', 'date'],
            'hasta' => ['nullable', 'date'],
            'buscar' => ['nullable', 'string', 'max:100'],
            'por_pagina' => ['nullable', 'integer', 'between:10,200'],
        ]);

        $q = Bitacora::with('usuario:id,nombre,usuario')->orderByDesc('id');
        if (!empty($d['user_id'])) $q->where('user_id', $d['user_id']);
        if (!empty($d['accion'])) $q->where('accion', $d['accion']);
        if (!empty($d['entidad'])) $q->where('entidad', $d['entidad']);
        if (!empty($d['desde'])) $q->where('created_at', '>=', $d['desde'] . ' 00:00:00');
        if (!empty($d['hasta'])) $q->where('created_at', '<=', $d['hasta'] . ' 23:59:59');
        if (!empty($d['buscar'])) {
            $t = '%' . $d['buscar'] . '%';
            $q->where(fn($w) => $w->where('entidad_id', 'like', $t)->orWhere('motivo', 'like', $t)
                ->orWhere('ip', 'like', $t)->orWhere('despues', 'like', $t)->orWhere('antes', 'like', $t));
        }

        $p = $q->paginate($d['por_pagina'] ?? 25);
        $p->getCollection()->transform(fn(Bitacora $b) => [
            'id' => $b->id,
            'fecha' => $b->created_at?->format('Y-m-d H:i:s'),
            'usuario' => $b->usuario ? ['id' => $b->usuario->id, 'nombre' => $b->usuario->nombre, 'usuario' => $b->usuario->usuario] : null,
            'accion' => $b->accion,
            'entidad' => $b->entidad,
            'entidad_id' => $b->entidad_id,
            'antes' => $b->antes,
            'despues' => $b->despues,
            'motivo' => $b->motivo,
            'ip' => $b->ip,
        ]);

        return $p;
    }

    // valores para los filtros: usuarios (también los desactivados) y las acciones y entidades que existen
    public function opciones()
    {
        return [
            'usuarios' => Administrador::orderBy('nombre')->get(['id', 'nombre', 'usuario', 'estado']),
            'acciones' => Bitacora::query()->distinct()->orderBy('accion')->pluck('accion'),
            'entidades' => Bitacora::query()->distinct()->orderBy('entidad')->pluck('entidad'),
        ];
    }
}
