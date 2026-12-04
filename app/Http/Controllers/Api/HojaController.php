<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Borrador;
use App\Models\Distrito;
use App\Models\Especie;
use App\Models\Movimiento;
use App\Models\Poseedor;
use App\Services\HojaCuadre;
use App\Services\RegistroMovimientos;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

// Hoja de cuadre mensual: lectura, guardado automático por fila y eliminación.
class HojaController extends Controller
{
    public function show(Request $request, Distrito $distrito, int $anio, int $mes, Especie $especie)
    {
        $this->autorizarVer($request, $distrito);
        $this->validarMes($anio, $mes);
        $periodo = HojaCuadre::periodo($distrito->id, $anio, $mes);

        return [
            'distrito' => $distrito->only(['id', 'codigo', 'nombre']),
            'especie' => $especie->only(['id', 'nombre', 'unidades']),
            'anio' => $anio, 'mes' => $mes,
            'periodo' => ['estado' => $periodo->estado],
            // último día del mes, sin pasar de hoy (no se registran movimientos con fecha futura)
            'fecha_defecto' => max(HojaCuadre::limites($anio, $mes)[0], min(HojaCuadre::limites($anio, $mes)[1], today()->toDateString())),
            'puede_editar' => !$periodo->cerrado() && $request->user()->puedeEditarDistrito($distrito->id, 'sistema.usar'),
            'poseedores' => Poseedor::where('distrito_id', $distrito->id)->where('activo', true)->orderBy('orden')
                ->get(['id', 'tipo', 'nombre']),
            'filas' => HojaCuadre::filas($distrito->id, $anio, $mes, $especie->id),
            'cuadre' => HojaCuadre::cuadre($distrito->id, $anio, $mes, $especie->id),
        ];
    }

    public function guardar(Request $request, Distrito $distrito, int $anio, int $mes, Especie $especie, string $uuid)
    {
        $this->autorizarEditar($request, $distrito);
        $this->validarMes($anio, $mes);
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $uuid), 422, 'Identificador de fila no válido.');

        $d = $request->validate([
            'tipo' => ['required', 'in:realizacion,nula'],
            'serie' => ['nullable', 'string', 'max:10'],
            'del' => ['nullable', 'integer', 'min:1', 'max:999999999'],
            'al' => ['nullable', 'integer', 'min:1', 'max:999999999'],
            'fecha' => ['nullable', 'date_format:Y-m-d'],
            'origen_id' => ['nullable', 'integer'],
            'nota' => ['nullable', 'string', 'max:255'],
            'orden' => ['nullable', 'numeric'],
            'version' => ['nullable', 'integer'],
        ]);
        [$desde, $hasta] = HojaCuadre::limites($anio, $mes);
        $d['fecha'] ??= $hasta;
        $hoja = HojaCuadre::clave($distrito->id, $anio, $mes, $especie->id);
        $guardada = Movimiento::where('fila_uuid', $uuid)->exists();

        // fila incompleta: se guarda como borrador sin tocar el inventario
        if (!isset($d['del'], $d['al'])) {
            if ($guardada) {
                return $this->rechazo($uuid, ['al' => ['Complete los números Del y Al; la fila guardada no se modificó.']], null);
            }
            $this->borrador($request, $uuid, $hoja, $d, null);
            return ['fila' => $this->fila($distrito, $anio, $mes, $especie, $uuid), 'cuadre' => null];
        }

        try {
            if ($d['al'] < $d['del']) {
                throw ValidationException::withMessages(['al' => 'El número Al debe ser mayor o igual que Del.']);
            }
            if ($d['fecha'] < $desde || $d['fecha'] > $hasta) {
                throw ValidationException::withMessages(['fecha' => 'La fecha debe estar dentro del mes de la hoja.']);
            }
            RegistroMovimientos::guardarFila($d + [
                'fila_uuid' => $uuid, 'distrito_id' => $distrito->id, 'especie_id' => $especie->id,
            ], $request->user());
        } catch (ValidationException $e) {
            $mensaje = collect($e->errors())->flatten()->first();
            if (!$guardada) $this->borrador($request, $uuid, $hoja, $d, $mensaje);
            return $this->rechazo($uuid, $e->errors(), $guardada ? null : $this->fila($distrito, $anio, $mes, $especie, $uuid));
        }

        return [
            'fila' => $this->fila($distrito, $anio, $mes, $especie, $uuid),
            'cuadre' => HojaCuadre::cuadre($distrito->id, $anio, $mes, $especie->id),
        ];
    }

    public function eliminar(Request $request, Distrito $distrito, int $anio, int $mes, Especie $especie, string $uuid)
    {
        $this->autorizarEditar($request, $distrito);
        $version = $request->query('version');
        RegistroMovimientos::eliminarFila($uuid, $version !== null ? (int) $version : null, $request->user(),
            $request->query('motivo'));

        return ['cuadre' => HojaCuadre::cuadre($distrito->id, $anio, $mes, $especie->id)];
    }

    private function fila(Distrito $distrito, int $anio, int $mes, Especie $especie, string $uuid): ?array
    {
        return collect(HojaCuadre::filas($distrito->id, $anio, $mes, $especie->id))->firstWhere('uuid', $uuid);
    }

    private function borrador(Request $request, string $uuid, string $hoja, array $d, ?string $error): void
    {
        $previo = Borrador::find($uuid);
        Borrador::updateOrCreate(['fila_uuid' => $uuid], [
            'hoja' => $hoja, 'orden' => $d['orden'] ?? null, 'error' => $error,
            'datos' => array_intersect_key($d, array_flip(['tipo', 'serie', 'del', 'al', 'fecha', 'origen_id', 'nota'])),
            'version' => ($previo?->version ?? 0) + 1, 'user_id' => $request->user()->id,
        ]);
    }

    private function rechazo(string $uuid, array $errores, ?array $fila)
    {
        return response()->json([
            'message' => collect($errores)->flatten()->first(),
            'errors' => $errores,
            'uuid' => $uuid,
            'fila' => $fila,
        ], 422);
    }

    private function validarMes(int $anio, int $mes): void
    {
        abort_unless($anio >= 2000 && $anio <= 2100 && $mes >= 1 && $mes <= 12, 404);
    }

    private function autorizarVer(Request $request, Distrito $distrito): void
    {
        $ids = $request->user()->distritosPermitidos();
        abort_unless($ids === null || in_array($distrito->id, $ids, true), 403, 'No tiene acceso a este distrito.');
    }

    private function autorizarEditar(Request $request, Distrito $distrito): void
    {
        abort_unless($request->user()->puedeEditarDistrito($distrito->id, 'sistema.usar'), 403, 'No puede registrar en este distrito.');
    }
}
