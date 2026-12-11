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
 * PhoneNormalizer
 */
final class PhoneNormalizer
{
    public function digitsOnly(string $phone): string
    {
        return preg_replace('/\D+/', '', $phone) ?? '';
    }

    public function normalize(string $phone): string
    {
        $digits = $this->digitsOnly($phone);
        if (strlen($digits) >= 12 && strlen($digits) <= 13 && str_starts_with($digits, '55')) {
            return substr($digits, 2);
        }

        return $digits;
    }

    public function isValid(string $phone): bool
    {
        $normalized = $this->normalize($phone);
        $len = strlen($normalized);
        if ($len !== 10 && $len !== 11) {
            return false;
        }

        $ddd = (int) substr($normalized, 0, 2);

        return $ddd >= 11 && $ddd <= 99;
    }

    public function toWhatsAppFormat(string $phone): string
    {
        $normalized = $this->normalize($phone);
        if (strlen($normalized) === 10 || strlen($normalized) === 11) {
            return '55' . $normalized;
        }

        return $normalized;
    }

    public function format(?string $phone): string
    {
        if ($phone === null || trim($phone) === '') {
            return '';
        }

        $normalized = $this->normalize($phone);
        $len = strlen($normalized);

        if ($len === 11) {
            return sprintf(
                '(%s) %s-%s',
                substr($normalized, 0, 2),
                substr($normalized, 2, 5),
                substr($normalized, 7, 4),
            );
        }

        if ($len === 10) {
            return sprintf(
                '(%s) %s-%s',
                substr($normalized, 0, 2),
                substr($normalized, 2, 4),
                substr($normalized, 6, 4),
            );
        }

        return trim($phone);
    }
}
