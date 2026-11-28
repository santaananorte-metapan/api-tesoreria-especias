<?php
use App\Services\HojaCuadre; use App\Models\{Distrito,Especie};
$d=Distrito::where('codigo','D01')->first();
foreach (['Cartas de Venta Continua','Fondo Vialidad'] as $n) {
  $e=Especie::where('nombre',$n)->first();
  $c=HojaCuadre::cuadre($d->id,2026,6,$e->id);
  echo "== $n jun-2026: anterior {$c['saldo_anterior']['cantidad']} ingresos {$c['ingresos']} realizadas {$c['realizadas']} nulas {$c['nulas']} salidas {$c['salidas']} final {$c['saldo_final']['cantidad']} cuadra ".($c['cuadra']?'si':'no')." venta {$c['venta']} descargo {$c['descargo']}\n";
  foreach($c['saldo_final']['rangos'] as $r) echo "   {$r['valor']} {$r['serie']} {$r['del']}-{$r['al']} ({$r['cantidad']})\n";
  echo "   filas: ".count(HojaCuadre::filas($d->id,2026,6,$e->id))."\n";
}
