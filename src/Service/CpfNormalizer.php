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

namespace App\Service;

/**
 * CpfNormalizer
 */
final class CpfNormalizer
{
    public function digitsOnly(string $cpf): string
    {
        return preg_replace('/\D+/', '', $cpf) ?? '';
    }

    public function format(string $cpf): string
    {
        $digits = $this->digitsOnly($cpf);
        if (strlen($digits) !== 11) {
            return trim($cpf);
        }

        return sprintf(
            '%s.%s.%s-%s',
            substr($digits, 0, 3),
            substr($digits, 3, 3),
            substr($digits, 6, 3),
            substr($digits, 9, 2),
        );
    }

    public function isValid(string $cpf): bool
    {
        $digits = $this->digitsOnly($cpf);
        if (strlen($digits) !== 11) {
            return false;
        }

        if (preg_match('/^(\d)\1{10}$/', $digits) === 1) {
            return false;
        }

        for ($t = 9; $t < 11; $t++) {
            $sum = 0;
            for ($c = 0; $c < $t; $c++) {
                $sum += ((int) $digits[$c]) * (($t + 1) - $c);
            }
            $expected = ((10 * $sum) % 11) % 10;
            if ((int) $digits[$t] !== $expected) {
                return false;
            }
        }

        return true;
    }
}
