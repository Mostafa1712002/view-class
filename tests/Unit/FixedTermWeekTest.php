<?php

namespace Tests\Unit;

use App\Support\FixedTermWeek;
use PHPUnit\Framework\TestCase;

class FixedTermWeekTest extends TestCase
{
    public function test_term_names_take_priority_over_sort_order(): void
    {
        foreach ([
            ['الترم الاول', 2, 1],
            ['الترم الثاني', 1, 2],
            ['الفصل الدراسي الاول', null, 1],
            ['فصل الثاني', null, 2],
            ['الفصل الاول', null, 1],
            ['الفصل الدراسى الاول', null, 1],
            ['الفصل الدراسي الثالث', 1, 3],
            ['الفَصْل الدِّراسـي الأَوَّل', null, 1],
            ['first semester', null, 1],
            ['SECOND SEMESTER', null, 2],
            ['xyz', 2, 2],
            ['xyz', 4, null],
            [null, null, null],
        ] as [$name, $sortOrder, $expected]) {
            $this->assertSame($expected, FixedTermWeek::termNumberFromName($name, $sortOrder), $name ?? '');
        }
    }

    public function test_weeks_use_sort_order_then_the_first_integer(): void
    {
        $this->assertSame(3, FixedTermWeek::weekNumberFromRow('الأسبوع 12', 3));
        $this->assertSame(19, FixedTermWeek::weekNumberFromRow('الأسبوع 19', 0));
        $this->assertSame(7, FixedTermWeek::weekNumberFromRow('الأسبوع ٧', null));
        $this->assertNull(FixedTermWeek::weekNumberFromRow('الأسبوع 20 من 3', 20));
        $this->assertNull(FixedTermWeek::weekNumberFromRow(null, null));
    }
}
