<?php

declare(strict_types=1);

/*
 * This file is part of the NovoSGA project.
 *
 * (c) Rogerio Lino <rogeriolino@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Module\DetailedScheduling;

use App\Module\DetailedScheduling\Service\HolidayCalendar;
use PHPUnit\Framework\TestCase;

final class HolidayCalendarTest extends TestCase
{
    public function testEasterCalculation(): void
    {
        $calendar = new HolidayCalendar();

        $this->assertSame('2026-04-05', $calendar->easter(2026)->format('Y-m-d'));
        $this->assertSame('2027-03-28', $calendar->easter(2027)->format('Y-m-d'));
    }

    public function testHolidaysIncludeNationalMovableAndBahiaStateHoliday(): void
    {
        $holidays = (new HolidayCalendar())->forYear(2026);
        $byDate = array_column($holidays, 'name', 'date');

        $this->assertSame('Confraternização Universal', $byDate['2026-01-01'] ?? null);
        $this->assertSame('Carnaval (terça-feira)', $byDate['2026-02-17'] ?? null);
        $this->assertSame('Sexta-feira Santa', $byDate['2026-04-03'] ?? null);
        $this->assertSame('Corpus Christi', $byDate['2026-06-04'] ?? null);
        $this->assertSame('Independência da Bahia', $byDate['2026-07-02'] ?? null);
        $this->assertSame('Natal', $byDate['2026-12-25'] ?? null);

        $dates = array_column($holidays, 'date');
        $sorted = $dates;
        sort($sorted);
        $this->assertSame($sorted, $dates);
    }
}
