<?php

namespace App\Services;

// Aritmética de intervalos cerrados [del, al]. Portada del sistema anterior (Inventario::neto).
// Costo O(k log k) en el número de rangos, sin importar cuántos documentos abarquen.
final class Rangos
{
    // posiciones cuyo conteo es >= $minimo, sumando 1 por cada rango de $mas y restando 1 por cada
    // rango de $menos. Devuelve intervalos disjuntos, ordenados y fusionados.
    public static function neto(array $mas, array $menos = [], int $minimo = 1): array
    {
        $delta = [];
        foreach ($mas as [$i, $f]) {
            $delta[$i] = ($delta[$i] ?? 0) + 1;
            $delta[$f + 1] = ($delta[$f + 1] ?? 0) - 1;
        }
        foreach ($menos as [$i, $f]) {
            $delta[$i] = ($delta[$i] ?? 0) - 1;
            $delta[$f + 1] = ($delta[$f + 1] ?? 0) + 1;
        }
        ksort($delta);

        $res = [];
        $conteo = 0;
        $desde = null;
        foreach ($delta as $pos => $d) {
            $antes = $conteo;
            $conteo += $d;
            if ($antes < $minimo && $conteo >= $minimo) {
                $desde = $pos;
            } elseif ($antes >= $minimo && $conteo < $minimo) {
                $res[] = [$desde, $pos - 1];
            }
        }
        return $res;
    }

    public static function union(array ...$grupos): array
    {
        return self::neto(array_merge(...($grupos ?: [[]])));
    }

    public static function interseccion(array $a, array $b): array
    {
        return self::neto(array_merge(self::neto($a), self::neto($b)), [], 2);
    }

    public static function resta(array $a, array $b): array
    {
        return self::neto(self::neto($a), self::neto($b));
    }

    public static function contiene(array $intervalos, int $del, int $al): bool
    {
        return self::neto([[$del, $al]], $intervalos) === [];
    }

    public static function total(array $intervalos): int
    {
        $n = 0;
        foreach ($intervalos as [$i, $f]) $n += $f - $i + 1;
        return $n;
    }

    // "1,001–1,050, 1,060" para mensajes
    public static function texto(array $intervalos, int $max = 6): string
    {
        $partes = array_map(fn($r) => $r[0] === $r[1]
            ? number_format($r[0])
            : number_format($r[0]) . '–' . number_format($r[1]), array_slice($intervalos, 0, $max));
        if (count($intervalos) > $max) $partes[] = '…';
        return implode(', ', $partes);
    }

    // convierte filas con del/al en intervalos
    public static function de(iterable $filas): array
    {
        $res = [];
        foreach ($filas as $r) $res[] = [(int) $r->del, (int) $r->al];
        return $res;
    }

    public static function serie(?string $serie): ?string
    {
        $serie = strtoupper(trim((string) $serie));
        return $serie === '' ? null : $serie;
    }
}
