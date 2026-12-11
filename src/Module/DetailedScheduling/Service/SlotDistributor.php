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

use InvalidArgumentException;

/**
 * Splits the vacancies of a shift evenly across its hourly blocks.
 */
final class SlotDistributor
{
    /**
     * @return array<int,array{hour:int,label:string,count:int,times:string[]}>
     */
    public function distribute(int $startHour, int $endHour, int $totalSlots): array
    {
        if ($startHour < 0 || $endHour > 24 || $endHour <= $startHour) {
            throw new InvalidArgumentException('error.turno.invalid_hours');
        }

        $hours = $endHour - $startHour;
        if ($totalSlots < 1 || $totalSlots > $hours * 60) {
            throw new InvalidArgumentException('error.turno.invalid_slots');
        }

        $base = intdiv($totalSlots, $hours);
        $remainder = $totalSlots % $hours;
        $blocks = [];

        for ($i = 0; $i < $hours; $i++) {
            $hour = $startHour + $i;
            $count = $base + ($i < $remainder ? 1 : 0);
            $step = $count > 0 ? intdiv(60, $count) : 60;

            $times = [];
            for ($s = 0; $s < $count; $s++) {
                $times[] = sprintf('%02d:%02d', $hour, $s * $step);
            }

            $blocks[] = [
                'hour' => $hour,
                'label' => sprintf('%02d:00 – %02d:00', $hour, $hour + 1),
                'count' => $count,
                'times' => $times,
            ];
        }

        return $blocks;
    }
}
