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

use App\Entity\AgendaFechamento;
use App\Entity\Agendamento;
use App\Entity\Servico;
use App\Entity\Unidade;
use App\Module\DetailedScheduling\Exception\FechamentoConflictException;
use App\Module\DetailedScheduling\Service\FechamentoService;
use App\Module\DetailedScheduling\Service\HolidayCalendar;
use App\Repository\AgendaFechamentoRepository;
use App\Repository\AgendamentoRepository;
use DateTime;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class FechamentoServiceTest extends TestCase
{
    public function testRequiresReasonTextWhenMotivoIsOutros(): void
    {
        $f = (new AgendaFechamento())
            ->setDataInicio(new DateTime('2026-12-24'))
            ->setDataFim(new DateTime('2026-12-25'))
            ->setAbrangencia(AgendaFechamento::ABRANGENCIA_DIA_INTEIRO)
            ->setMotivoTipo(AgendaFechamento::MOTIVO_OUTROS)
            ->setMotivoOutros('   ');

        $service = $this->makeService();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('error.fechamento.reason_required');
        $service->validate($f);
    }

    public function testBlocksCreationWhenScheduledPatientsExist(): void
    {
        $agendamento = new Agendamento();
        $agendamentoRepo = $this->createStub(AgendamentoRepository::class);
        $agendamentoRepo->method('findActiveInRange')->willReturn([$agendamento]);

        $service = $this->makeService(agendamentoRepo: $agendamentoRepo);

        $f = (new AgendaFechamento())
            ->setDataInicio(new DateTime('2026-12-24'))
            ->setDataFim(new DateTime('2026-12-24'))
            ->setAbrangencia(AgendaFechamento::ABRANGENCIA_DIA_INTEIRO)
            ->setMotivoTipo(AgendaFechamento::MOTIVO_FERIADO);

        try {
            $service->create($f, null);
            $this->fail('Expected FechamentoConflictException');
        } catch (FechamentoConflictException $e) {
            $this->assertCount(1, $e->getAgendamentos());
        }
    }

    public function testIsClosedEvaluatesWholeDayAndTimeWindowAndService(): void
    {
        $unidade = (new Unidade())->setId(1);
        $servico1 = (new Servico())->setId(10);
        $servico2 = (new Servico())->setId(20);

        $partialClosure = (new AgendaFechamento())
            ->setUnidade($unidade)
            ->setServico($servico1)
            ->setDataInicio(new DateTime('2026-12-30'))
            ->setDataFim(new DateTime('2026-12-30'))
            ->setAbrangencia(AgendaFechamento::ABRANGENCIA_HORARIO)
            ->setHoraInicio(new DateTime('1970-01-01 13:00:00'))
            ->setHoraFim(new DateTime('1970-01-01 17:00:00'));

        $repo = $this->createStub(AgendaFechamentoRepository::class);
        $repo->method('findCoveringDate')->willReturn([$partialClosure]);

        $service = $this->makeService(fechamentoRepo: $repo);
        $date = new DateTimeImmutable('2026-12-30');

        $this->assertFalse($service->isClosed($unidade, $servico1, $date, '09:00'));
        $this->assertTrue($service->isClosed($unidade, $servico1, $date, '13:00'));
        $this->assertTrue($service->isClosed($unidade, $servico1, $date, '16:45'));
        $this->assertFalse($service->isClosed($unidade, $servico1, $date, '17:00'));
        $this->assertFalse($service->isClosed($unidade, $servico2, $date, '14:00'));
    }

    private function makeService(
        ?AgendaFechamentoRepository $fechamentoRepo = null,
        ?AgendamentoRepository $agendamentoRepo = null,
    ): FechamentoService {
        return new FechamentoService(
            $this->createStub(EntityManagerInterface::class),
            $fechamentoRepo ?? $this->createStub(AgendaFechamentoRepository::class),
            $agendamentoRepo ?? $this->createStub(AgendamentoRepository::class),
            new HolidayCalendar(),
        );
    }
}
