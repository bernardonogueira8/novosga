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

use App\Module\DetailedScheduling\Dto\PacienteLookupResult;

/**
 * Default no-op provider used when no external CPF API is configured.
 */
final class NullPacienteLookupProvider implements PacienteLookupProviderInterface
{
    public function isConfigured(): bool
    {
        return false;
    }

    public function findByCpf(string $cpfDigits): ?PacienteLookupResult
    {
        return null;
    }
}
