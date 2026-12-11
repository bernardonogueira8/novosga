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

namespace App\Module\DetailedScheduling\Service;

use App\Entity\AgendaFechamento;
use DateTimeImmutable;

/**
 * Brazilian national holidays (fixed and Easter-based) plus Bahia state holiday.
 */
final class HolidayCalendar
{
    /**
     * @return array<int,array{date:string,name:string,motivo:string}>
     */
    public function forYear(int $year): array
    {
        $easter = $this->easter($year);
        $offset = static fn (int $days): string => $easter->modify(sprintf('%+d days', $days))->format('Y-m-d');
        $fixed = static fn (int $month, int $day): string => sprintf('%04d-%02d-%02d', $year, $month, $day);

        $feriado = AgendaFechamento::MOTIVO_FERIADO;
        $facultativo = AgendaFechamento::MOTIVO_PONTO_FACULTATIVO;

        $holidays = [
            ['date' => $fixed(1, 1), 'name' => 'Confraternização Universal', 'motivo' => $feriado],
            ['date' => $offset(-48), 'name' => 'Carnaval (segunda-feira)', 'motivo' => $facultativo],
            ['date' => $offset(-47), 'name' => 'Carnaval (terça-feira)', 'motivo' => $facultativo],
            ['date' => $offset(-2), 'name' => 'Sexta-feira Santa', 'motivo' => $feriado],
            ['date' => $fixed(4, 21), 'name' => 'Tiradentes', 'motivo' => $feriado],
            ['date' => $fixed(5, 1), 'name' => 'Dia do Trabalho', 'motivo' => $feriado],
            ['date' => $offset(60), 'name' => 'Corpus Christi', 'motivo' => $facultativo],
            ['date' => $fixed(7, 2), 'name' => 'Independência da Bahia', 'motivo' => $feriado],
            ['date' => $fixed(9, 7), 'name' => 'Independência do Brasil', 'motivo' => $feriado],
            ['date' => $fixed(10, 12), 'name' => 'Nossa Senhora Aparecida', 'motivo' => $feriado],
            ['date' => $fixed(11, 2), 'name' => 'Finados', 'motivo' => $feriado],
            ['date' => $fixed(11, 15), 'name' => 'Proclamação da República', 'motivo' => $feriado],
            ['date' => $fixed(11, 20), 'name' => 'Dia da Consciência Negra', 'motivo' => $feriado],
            ['date' => $fixed(12, 25), 'name' => 'Natal', 'motivo' => $feriado],
        ];

        usort($holidays, static fn (array $a, array $b): int => strcmp($a['date'], $b['date']));

        return $holidays;
    }

    /** Anonymous Gregorian algorithm (Meeus/Jones/Butcher). */
    public function easter(int $year): DateTimeImmutable
    {
        $a = $year % 19;
        $b = intdiv($year, 100);
        $c = $year % 100;
        $d = intdiv($b, 4);
        $e = $b % 4;
        $f = intdiv($b + 8, 25);
        $g = intdiv($b - $f + 1, 3);
        $h = (19 * $a + $b - $d - $g + 15) % 30;
        $i = intdiv($c, 4);
        $k = $c % 4;
        $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7;
        $m = intdiv($a + 11 * $h + 22 * $l, 451);
        $month = intdiv($h + $l - 7 * $m + 114, 31);
        $day = (($h + $l - 7 * $m + 114) % 31) + 1;

        return new DateTimeImmutable(sprintf('%04d-%02d-%02d', $year, $month, $day));
    }
}
