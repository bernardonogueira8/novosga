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

namespace App\Module\DetailedScheduling\Exception;

use Novosga\Entity\AgendamentoInterface;
use RuntimeException;

/**
 * Thrown when a closure would affect patients that are already scheduled.
 */
final class FechamentoConflictException extends RuntimeException
{
    /** @param AgendamentoInterface[] $agendamentos */
    public function __construct(private readonly array $agendamentos)
    {
        parent::__construct('error.fechamento.conflict');
    }

    /** @return AgendamentoInterface[] */
    public function getAgendamentos(): array
    {
        return $this->agendamentos;
    }
}
