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

use App\Entity\AgendaTurno;
use App\Entity\Servico;
use App\Entity\Unidade;
use App\Module\DetailedScheduling\Service\AgendaTurnoService;
use App\Module\DetailedScheduling\Service\SlotDistributor;
use App\Repository\AgendaTurnoRepository;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class AgendaTurnoServiceTest extends TestCase
{
    public function testRejectsOverlappingShiftOnSharedWeekday(): void
    {
        $existing = $this->makeTurno('Manhã', [1, 2, 3], 8, 12, 16);
        $candidate = $this->makeTurno('Conflito', [3, 4], 11, 15, 16);

        $repo = $this->createStub(AgendaTurnoRepository::class);
        $repo->method('findActiveSiblings')->willReturn([$existing]);

        $service = new AgendaTurnoService(
            $this->createStub(EntityManagerInterface::class),
            $repo,
            new SlotDistributor(),
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('error.turno.overlap');
        $service->validate($candidate);
    }

    public function testAllowsAdjacentNonOverlappingShiftsOnSameDay(): void
    {
        $morning = $this->makeTurno('Manhã', [1, 2, 3, 4, 5], 8, 12, 16);
        $afternoon = $this->makeTurno('Tarde', [1, 2, 3, 4, 5], 12, 17, 20);

        $repo = $this->createStub(AgendaTurnoRepository::class);
        $repo->method('findActiveSiblings')->willReturn([$morning]);

        $service = new AgendaTurnoService(
            $this->createStub(EntityManagerInterface::class),
            $repo,
            new SlotDistributor(),
        );

        $service->validate($afternoon);
        $this->assertSame(5, count($service->slotsFor($afternoon)));
    }

    public function testRejectsEmptyDays(): void
    {
        $turno = $this->makeTurno('Sem dias', [], 8, 12, 8);

        $service = new AgendaTurnoService(
            $this->createStub(EntityManagerInterface::class),
            $this->createStub(AgendaTurnoRepository::class),
            new SlotDistributor(),
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('error.turno.invalid_days');
        $service->validate($turno);
    }

    /** @param int[] $days */
    private function makeTurno(string $name, array $days, int $start, int $end, int $slots): AgendaTurno
    {
        return (new AgendaTurno())
            ->setUnidade((new Unidade())->setId(1))
            ->setServico((new Servico())->setId(1))
            ->setNome($name)
            ->setDiasSemana($days)
            ->setHoraInicio(new DateTime(sprintf('1970-01-01 %02d:00:00', $start)))
            ->setHoraFim(new DateTime(sprintf('1970-01-01 %02d:00:00', $end)))
            ->setTotalVagas($slots)
            ->setAtivo(true);
    }
}
