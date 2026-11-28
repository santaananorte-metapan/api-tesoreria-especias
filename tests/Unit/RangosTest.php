<?php

namespace Tests\Unit;

use App\Services\Rangos;
use PHPUnit\Framework\TestCase;

class RangosTest extends TestCase
{
    public function test_neto_resta_y_fusiona(): void
    {
        $this->assertSame([[1, 19], [31, 49], [51, 100]], Rangos::neto([[1, 100]], [[20, 30], [50, 50]]));
        $this->assertSame([[1, 10]], Rangos::neto([[1, 5], [6, 10]]));
    }

    public function test_interseccion_y_contiene(): void
    {
        $this->assertSame([[5, 10]], Rangos::interseccion([[1, 10]], [[5, 20]]));
        $this->assertTrue(Rangos::contiene([[1, 10], [20, 30]], 21, 25));
        $this->assertFalse(Rangos::contiene([[1, 10], [20, 30]], 9, 21));
    }

    public function test_total_y_texto(): void
    {
        $this->assertSame(16, Rangos::total([[1, 10], [20, 25]]));
        $this->assertSame('1,001–1,050, 1,060', Rangos::texto([[1001, 1050], [1060, 1060]]));
    }

    public function test_serie_normalizada(): void
    {
        $this->assertSame('A', Rangos::serie(' a '));
        $this->assertNull(Rangos::serie('  '));
    }
}
