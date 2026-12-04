<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Bitacora;
use App\Services\Firmas;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

// Reportes oficiales → Firmas: cargos que firman, quién ocupa cada cargo desde qué fecha y qué cargos firma cada formulario.
// Los PDF emitidos al cerrar un mes no cambian; un reporte vuelto a generar usa a quien estaba vigente ese mes.
class FirmaController extends Controller
{
    private const MAX_FIRMAS = 2;

    public function index()
    {
        $hoy = today()->toDateString();
        $firmantes = DB::table('firmantes')->orderByDesc('vigente_desde')->get()->groupBy('cargo_firma_id');
        $cargos = DB::table('cargos_firma')->orderBy('id')->get()->map(fn($c) => [
            'id' => $c->id, 'nombre' => $c->nombre,
            'actual' => Firmas::vigente($c->id, $hoy),
            'historial' => ($firmantes[$c->id] ?? collect())->values(),
            'usado_en' => DB::table('firmas_documento')->where('cargo_firma_id', $c->id)->count(),
        ]);
        $asignadas = DB::table('firmas_documento')->get()->groupBy('tipo');
        $formatos = DB::table('formatos_firma')->get()->keyBy('tipo');
        $documentos = collect(config('especies.formularios'))->map(fn($f, $tipo) => [
            'tipo' => $tipo, 'codigo' => $f['codigo'], 'nombre' => $f['encabezado'],
            'salto_pagina' => (bool) ($formatos[$tipo]->salto_pagina ?? false),
            'espacio_mm' => (int) ($formatos[$tipo]->espacio_mm ?? 15),
            'cargos' => collect(range(1, self::MAX_FIRMAS))->map(fn($p) => ($asignadas[$tipo] ?? collect())->firstWhere('posicion', $p)?->cargo_firma_id)->all(),
        ])->values();
        return ['cargos' => $cargos, 'documentos' => $documentos];
    }

    public function guardarCargo(Request $request, ?int $id = null)
    {
        $d = $request->validate(['nombre' => ['required', 'string', 'max:100', Rule::unique('cargos_firma', 'nombre')->ignore($id)]],
            ['nombre.unique' => 'Ya existe un cargo con ese nombre.', 'nombre.required' => 'Escriba el nombre del cargo.']);
        if ($id) {
            abort_unless(DB::table('cargos_firma')->where('id', $id)->exists(), 404);
            DB::table('cargos_firma')->where('id', $id)->update(['nombre' => $d['nombre'], 'updated_at' => now()]);
        } else {
            $id = DB::table('cargos_firma')->insertGetId(['nombre' => $d['nombre'], 'created_at' => now(), 'updated_at' => now()]);
        }
        Bitacora::registrar('guardar', 'cargo_firma', $id, null, $d);
        return $this->index();
    }

    public function eliminarCargo(int $id)
    {
        if (DB::table('firmas_documento')->where('cargo_firma_id', $id)->exists()) {
            throw ValidationException::withMessages(['cargo' => 'Ese cargo firma algún documento: quítelo de los documentos primero.']);
        }
        $antes = DB::table('cargos_firma')->find($id);
        abort_unless($antes, 404);
        DB::table('cargos_firma')->where('id', $id)->delete();
        Bitacora::registrar('eliminar', 'cargo_firma', $id, (array) $antes);
        return $this->index();
    }

    // nueva persona en el cargo desde una fecha (si ya hay una con esa misma fecha, se corrige)
    public function guardarFirmante(Request $request, int $cargo)
    {
        abort_unless(DB::table('cargos_firma')->where('id', $cargo)->exists(), 404);
        $d = $request->validate([
            'nombre' => ['required', 'string', 'max:150'],
            'cargo' => ['required', 'string', 'max:150'],
            'vigente_desde' => ['required', 'date'],
        ], ['nombre.required' => 'Escriba el nombre de quien firma.', 'cargo.required' => 'Escriba el cargo que sale bajo la firma.',
            'vigente_desde.required' => 'Indique desde qué fecha firma.']);
        $d['nombre'] = mb_strtoupper(trim($d['nombre']));
        $d['cargo'] = mb_strtoupper(trim($d['cargo']));
        $d['vigente_desde'] = substr($d['vigente_desde'], 0, 10);
        $antes = DB::table('firmantes')->where(['cargo_firma_id' => $cargo, 'vigente_desde' => $d['vigente_desde']])->first();
        DB::table('firmantes')->updateOrInsert(['cargo_firma_id' => $cargo, 'vigente_desde' => $d['vigente_desde']],
            ['nombre' => $d['nombre'], 'cargo' => $d['cargo'], 'updated_at' => now()] + ($antes ? [] : ['created_at' => now()]));
        Bitacora::registrar($antes ? 'editar' : 'crear', 'firmante', $cargo, $antes ? (array) $antes : null, $d);
        return $this->index();
    }

    public function eliminarFirmante(int $id)
    {
        $f = DB::table('firmantes')->find($id);
        abort_unless($f, 404);
        if (DB::table('firmantes')->where('cargo_firma_id', $f->cargo_firma_id)->count() < 2) {
            throw ValidationException::withMessages(['firmante' => 'Es la única persona del cargo: registre a quien lo reemplaza en vez de borrarla.']);
        }
        DB::table('firmantes')->where('id', $id)->delete();
        Bitacora::registrar('eliminar', 'firmante', $id, (array) $f);
        return $this->index();
    }

    // presentación de las firmas del documento: hoja aparte y espacio arriba para firmar (mm)
    public function guardarFormato(Request $request, string $tipo)
    {
        abort_unless(config("especies.formularios.$tipo"), 404);
        $d = $request->validate([
            'salto_pagina' => ['required', 'boolean'],
            'espacio_mm' => ['required', 'integer', 'min:0', 'max:150'],
        ], ['espacio_mm.max' => 'El espacio no puede pasar de 150 mm.', 'espacio_mm.min' => 'El espacio no puede ser negativo.']);
        $antes = DB::table('formatos_firma')->where('tipo', $tipo)->first();
        DB::table('formatos_firma')->updateOrInsert(['tipo' => $tipo], $d);
        Bitacora::registrar('editar', 'formato_firma', null, $antes ? (array) $antes : null, ['tipo' => $tipo] + $d);
        return $this->index();
    }

    // cargos que firman un documento, de izquierda a derecha (null = sin firma en esa posición)
    public function guardarDocumento(Request $request, string $tipo)
    {
        abort_unless(config("especies.formularios.$tipo"), 404);
        $d = $request->validate([
            'cargos' => ['present', 'array', 'max:' . self::MAX_FIRMAS],
            'cargos.*' => ['nullable', 'integer', 'exists:cargos_firma,id'],
        ]);
        $cargos = array_values(array_filter($d['cargos']));
        if (count($cargos) !== count(array_unique($cargos))) {
            throw ValidationException::withMessages(['cargos' => 'El mismo cargo no puede firmar dos veces.']);
        }
        if (!$cargos) {
            throw ValidationException::withMessages(['cargos' => 'El documento necesita al menos una firma.']);
        }
        DB::transaction(function () use ($tipo, $cargos) {
            DB::table('firmas_documento')->where('tipo', $tipo)->delete();
            foreach ($cargos as $i => $c) DB::table('firmas_documento')->insert(['tipo' => $tipo, 'posicion' => $i + 1, 'cargo_firma_id' => $c]);
        });
        Bitacora::registrar('editar', 'firmas_documento', null, null, ['tipo' => $tipo, 'cargos' => $cargos]);
        return $this->index();
    }
}
