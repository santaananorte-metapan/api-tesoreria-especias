<?php

namespace App\Services;

use App\Models\Bitacora;
use App\Models\Compra;
use App\Models\Denominacion;
use App\Models\Distrito;
use App\Models\Especie;
use App\Models\Lote;
use App\Models\LoteRango;
use App\Models\Movimiento;
use App\Models\Poseedor;
use App\Models\Administrador;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;
use RuntimeException;

// Carga movimientos tomados de los libros Excel de Tesorería (formato CSV del histórico):
// fecha,movimiento,distrito,destino,tipo_especie,valor,serie,del,al,cantidad,factura,nota
// - SALDO_INICIAL / COMPRA: una compra por factura. Si la factura es de un solo distrito ingresa directo a su
//   bodega; si es de varios, ingresa a la bodega general y se traslada el mismo día (bodega general opcional).
// - TRASLADO, REALIZACION, NULA: salen de la bodega del distrito (los libros no dicen qué caja).
// Cada fila lleva un uuid derivado de su contenido: volver a cargar el mismo archivo no duplica nada.
// Todo ocurre en una transacción y al final se verifica la historia de cada lote tocado.
final class CargaLibros
{
    private const ESPACIO = '6f1c2b9e-5d3a-4c1e-9a77-0e5d2c8b4f10';

    private int $usuario;
    private array $bodegas;
    private int $general;
    private array $distritos;
    private array $especies;
    private array $tocados = [];
    private array $conteo = [];

    public function __construct(private string $origen)
    {
        // la carga queda a nombre del primer usuario activo que usa el sistema (editor); si no hay, del admin
        $this->usuario = Administrador::permission('sistema.usar')->where('estado', true)->orderBy('id')->value('id')
            ?? Administrador::role('admin')->where('estado', true)->orderBy('id')->value('id')
            ?? throw new RuntimeException('Falta un usuario activo con el rol editor o admin.');
        $this->distritos = Distrito::pluck('id', 'codigo')->all();
        $this->bodegas = Poseedor::whereNotNull('distrito_id')->where('tipo', Poseedor::BODEGA)->pluck('id', 'distrito_id')->all();
        $this->general = Poseedor::whereNull('distrito_id')->where('tipo', Poseedor::BODEGA)->value('id');
        $this->especies = Especie::pluck('id', 'nombre')->all();
    }

    public static function leer(string $archivo): array
    {
        $fh = @fopen($archivo, 'r') ?: throw new RuntimeException("No se encontró $archivo");
        $cabecera = fgetcsv($fh, null, ',', '"', '');
        $filas = [];
        while (($r = fgetcsv($fh, null, ',', '"', '')) !== false) {
            if ($r === [null]) continue;
            $f = array_combine($cabecera, $r);
            $f['serie'] = Rangos::serie($f['serie']);
            foreach (['del', 'al', 'cantidad'] as $k) $f[$k] = (int) $f[$k];
            if ($f['al'] - $f['del'] + 1 !== $f['cantidad']) {
                throw new RuntimeException('Cantidad que no cuadra con el rango: ' . implode(',', $r));
            }
            $filas[] = $f;
        }
        fclose($fh);
        return $filas;
    }

    // devuelve cuántos movimientos se insertaron por tipo (los ya cargados se saltan)
    public function cargar(array $filas, string $observacion): array
    {
        $filas = collect($filas)->groupBy('movimiento');
        $this->comprobarMeses($filas->flatten(1));

        DB::transaction(function () use ($filas, $observacion) {
            foreach ($filas->get('SALDO_INICIAL', collect())->groupBy('distrito') as $codigo => $grupo) {
                $this->comprar("SALDO-INICIAL-{$codigo}", $grupo, 'Existencias al 31/10/2025 según los libros de especies (carga inicial)');
            }
            foreach ($filas->get('COMPRA', collect())->groupBy('factura') as $factura => $grupo) {
                $this->comprar((string) $factura, $grupo, "Compra al M.H. registrada en los libros de especies ($observacion)");
            }
            foreach ($filas->get('TRASLADO', collect()) as $f) {
                $origen = $this->distritos[$f['distrito']];
                $this->mover('traslado', $f, $origen, $this->bodegas[$origen], $this->bodegas[$this->distritos[$f['destino']]]);
            }
            foreach (['REALIZACION' => 'realizacion', 'NULA' => 'nula'] as $clave => $tipo) {
                foreach ($filas->get($clave, collect()) as $f) {
                    $d = $this->distritos[$f['distrito']];
                    $this->mover($tipo, $f, $d, $this->bodegas[$d], null);
                }
            }
            $this->verificar();
            if (array_sum($this->conteo)) {
                Bitacora::create(['user_id' => auth()->id() ?? $this->usuario, 'accion' => 'crear', 'entidad' => 'carga_libros',
                    'despues' => ['origen' => $this->origen, 'movimientos' => $this->conteo],
                    'motivo' => "Carga de movimientos desde los libros Excel ($observacion)"]);
            }
        });
        return $this->conteo;
    }

    // no se carga nada en un mes cerrado
    private function comprobarMeses(Collection $filas): void
    {
        foreach ($filas as $f) {
            foreach (array_filter([$f['distrito'], $f['destino'] ?? null]) as $codigo) {
                $id = $this->distritos[$codigo] ?? throw new RuntimeException("Distrito desconocido: $codigo");
                $fecha = Carbon::parse($f['fecha']);
                $cerrado = DB::table('periodos')->where(['distrito_id' => $id, 'anio' => $fecha->year, 'mes' => $fecha->month, 'estado' => 'cerrado'])->exists();
                if ($cerrado) throw new RuntimeException("El mes {$fecha->format('m/Y')} de $codigo está cerrado: reábralo antes de cargar.");
            }
        }
    }

    private function denominacion(array $f): Denominacion
    {
        $especieId = $this->especies[$f['tipo_especie']] ?? throw new RuntimeException("Especie desconocida: {$f['tipo_especie']}");
        $dens = Denominacion::where('especie_id', $especieId)->when($f['valor'] !== '', fn($q) => $q->where('valor', $f['valor']))->get();
        if ($dens->count() !== 1) throw new RuntimeException("Denominación ambigua de {$f['tipo_especie']} '{$f['valor']}'.");
        return $dens->first();
    }

    private function uuid(string ...$partes): string
    {
        return Uuid::uuid5(self::ESPACIO, implode('|', $partes))->toString();
    }

    private function comprar(string $factura, Collection $filas, string $observaciones): void
    {
        if (Compra::where('numero_factura', $factura)->exists()) return; // ya cargada (o registrada a mano)
        $codigos = $filas->pluck('distrito')->unique();
        $directo = $codigos->count() === 1;
        $destino = $directo ? $this->bodegas[$this->distritos[$codigos->first()]] : $this->general;

        $compra = Compra::create(['numero_factura' => $factura, 'fecha' => $filas->min('fecha'), 'poseedor_destino_id' => $destino,
            'observaciones' => $observaciones, 'user_id' => $this->usuario]);

        foreach ($filas as $f) {
            $den = $this->denominacion($f);
            $lote = Lote::create(['compra_id' => $compra->id, 'especie_id' => $den->especie_id, 'denominacion_id' => $den->id, 'serie' => $f['serie']]);
            $lote->rangos()->create(['del' => $f['del'], 'al' => $f['al']]);

            $this->insertar('ingreso', $f['fecha'], $directo ? $this->distritos[$f['distrito']] : null, $lote, $f['del'], $f['al'],
                null, $destino, $compra->id);
            if (!$directo) {
                $d = $this->distritos[$f['distrito']];
                $this->insertar('traslado', $f['fecha'], $d, $lote, $f['del'], $f['al'], $this->general, $this->bodegas[$d], null,
                    "Entrega de la factura N° {$factura}");
            }
        }
    }

    // parte el rango según los lotes (compras vigentes) de esa especie y serie
    private function mover(string $tipo, array $f, int $distritoId, int $origen, ?int $destino): void
    {
        $den = $this->denominacion($f);
        $piezas = LoteRango::query()->join('lotes', 'lotes.id', '=', 'lote_rangos.lote_id')
            ->join('compras', 'compras.id', '=', 'lotes.compra_id')->whereNull('compras.deleted_at')
            ->where('lotes.especie_id', $den->especie_id)
            ->where(fn($q) => $f['serie'] === null ? $q->whereNull('lotes.serie') : $q->where('lotes.serie', $f['serie']))
            ->where('lote_rangos.del', '<=', $f['al'])->where('lote_rangos.al', '>=', $f['del'])
            ->orderBy('lote_rangos.del')->get(['lote_rangos.lote_id', 'lote_rangos.del', 'lote_rangos.al']);

        $falta = [[$f['del'], $f['al']]];
        foreach ($piezas as $p) {
            $lote = Lote::find($p->lote_id);
            foreach (Rangos::interseccion($falta, [[(int) $p->del, (int) $p->al]]) as [$a, $b]) {
                if ($lote->denominacion_id !== $den->id) {
                    throw new RuntimeException("{$tipo} {$a}-{$b} ({$f['tipo_especie']}): el lote es de otra denominación.");
                }
                $this->insertar($tipo, $f['fecha'], $distritoId, $lote, $a, $b, $origen, $destino, null, ($f['nota'] ?? '') ?: null);
            }
            $falta = Rangos::resta($falta, [[(int) $p->del, (int) $p->al]]);
        }
        if ($falta) {
            throw new RuntimeException("{$tipo} de {$f['distrito']} {$f['tipo_especie']} {$f['fecha']}: ningún lote comprado contiene " . Rangos::texto($falta));
        }
    }

    private function insertar(string $tipo, string $fecha, ?int $distritoId, Lote $lote, int $del, int $al, ?int $origen, ?int $destino,
                              ?int $compraId, ?string $nota = null): void
    {
        $uuid = $this->uuid($tipo, $fecha, (string) $distritoId, (string) $lote->id, (string) $del, (string) $al, (string) $origen, (string) $destino);
        if (Movimiento::withTrashed()->where('fila_uuid', $uuid)->exists()) return;

        $cantidad = $al - $del + 1;
        $costo = $venta = null;
        if (in_array($tipo, ['realizacion', 'nula'], true)) {
            $t = Tarifas::vigente($distritoId, $lote->denominacion_id, $fecha);
            $costo = (float) ($t?->precio_costo ?? 0);
            $venta = $tipo === 'realizacion' && $t?->precio_venta !== null ? (float) $t->precio_venta : null;
        }
        Movimiento::create([
            'fila_uuid' => $uuid, 'tipo' => $tipo, 'fecha' => $fecha, 'distrito_id' => $distritoId,
            'especie_id' => $lote->especie_id, 'denominacion_id' => $lote->denominacion_id, 'lote_id' => $lote->id,
            'serie' => $lote->serie, 'del' => $del, 'al' => $al, 'cantidad' => $cantidad, 'origen_id' => $origen, 'destino_id' => $destino,
            'precio_costo' => $costo, 'precio_venta' => $venta,
            'monto_venta' => $venta ? Tarifas::milesimas($cantidad * $venta) : 0,
            'monto_costo' => $costo ? Tarifas::milesimas($cantidad * $costo) : 0,
            'compra_id' => $compraId, 'nota' => $nota, 'created_by' => $this->usuario,
        ]);
        foreach (array_filter([$origen, $destino]) as $p) $this->tocados["$p|{$lote->id}"] = [$p, $lote->id];
        $this->conteo[$tipo] = ($this->conteo[$tipo] ?? 0) + 1;
    }

    private function verificar(): void
    {
        foreach ($this->tocados as [$p, $l]) {
            if ($error = Existencias::verificar((int) $p, (int) $l)) throw new RuntimeException($error);
        }
    }
}
