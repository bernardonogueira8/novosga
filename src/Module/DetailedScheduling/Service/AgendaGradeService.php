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

use App\Entity\AgendaExcecaoDiaria;
use App\Entity\AgendaListaEspera;
use App\Entity\Agendamento;
use App\Entity\AgendamentoDetalhe;
use App\Entity\AgendaTurno;
use App\Entity\Atendimento;
use App\Entity\Usuario;
use App\Repository\AgendaExcecaoDiariaRepository;
use App\Repository\AgendaListaEsperaRepository;
use App\Repository\AgendamentoDetalheRepository;
use App\Repository\AgendamentoRepository;
use App\Repository\AgendaTurnoRepository;
use App\Repository\PrioridadeRepository;
use App\Service\AtendimentoService;
use App\Service\CpfNormalizer;
use App\Service\ExtraModulesSettingsService;
use App\Service\MercureService;
use App\Service\PhoneNormalizer;
use DateTime;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Novosga\Entity\AgendamentoInterface;
use Novosga\Entity\AtendimentoInterface;
use Novosga\Entity\ClienteInterface;
use Novosga\Entity\PrioridadeInterface;
use Novosga\Entity\ServicoInterface;
use Novosga\Entity\UnidadeInterface;
use Psr\Clock\ClockInterface;

/**
 * Core scheduling engine for calendar availability, hourly grid, booking, daily overrides, waitlist, and check-in.
 */
class AgendaGradeService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AgendaTurnoRepository $turnoRepository,
        private readonly AgendaExcecaoDiariaRepository $excecaoRepository,
        private readonly AgendaListaEsperaRepository $esperaRepository,
        private readonly AgendamentoRepository $agendamentoRepository,
        private readonly AgendamentoDetalheRepository $detalheRepository,
        private readonly PrioridadeRepository $prioridadeRepository,
        private readonly SlotDistributor $slotDistributor,
        private readonly FechamentoService $fechamentoService,
        private readonly AtendimentoService $atendimentoService,
        private readonly ExtraModulesSettingsService $extraModulesSettings,
        private readonly MercureService $mercureService,
        private readonly CpfNormalizer $cpfNormalizer,
        private readonly PhoneNormalizer $phoneNormalizer,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * Computes monthly calendar availability, per-day status, shift summaries, and top KPIs.
     *
     * @return array<string,mixed>
     */
    public function getMonthlyCalendar(
        UnidadeInterface $unidade,
        int $year,
        int $month,
        ?ServicoInterface $servico = null,
        ?int $turnoId = null,
    ): array {
        $tz = $unidade->getDateTimeZone();
        $nowLocal = $this->clock->now()->setTimezone($tz);
        $todayStr = $nowLocal->format('Y-m-d');
        $maxDateStr = $nowLocal->modify('+2 years')->format('Y-m-d');

        $firstDay = new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month), $tz);
        $daysInMonth = (int) $firstDay->format('t');
        $lastDay = $firstDay->modify(sprintf('+%d days', $daysInMonth - 1));

        $turnos = $this->filterActiveTurnos($unidade, $servico, $turnoId);
        $excecoes = $this->excecaoRepository->mapForUnidadeInRange($unidade, $firstDay, $lastDay);
        $agendamentos = $this->agendamentoRepository->findNonCanceledInRange($unidade, $firstDay, $lastDay, $servico);

        /** @var array<string,array<string,int>> $bookedByDayAndTime */
        $bookedByDayAndTime = [];
        foreach ($agendamentos as $ag) {
            $d = $ag->getData()?->format('Y-m-d');
            $sId = $ag->getServico()?->getId();
            $h = $ag->getHora()?->format('H:i');
            if ($d !== null && $sId !== null && $h !== null) {
                $bookedByDayAndTime[$d]["{$sId}:{$h}"] = ($bookedByDayAndTime[$d]["{$sId}:{$h}"] ?? 0) + 1;
            }
        }

        $days = [];
        $openDaysCount = 0;
        $totalFreeSlots = 0;
        $nextFree = null;

        for ($day = 1; $day <= $daysInMonth; $day++) {
            $date = new DateTimeImmutable(sprintf('%04d-%02d-%02d', $year, $month, $day), $tz);
            $dateStr = $date->format('Y-m-d');
            $isoWeekday = (int) $date->format('N');

            if ($dateStr < $todayStr) {
                $days[] = [
                    'day' => $day,
                    'date' => $dateStr,
                    'weekday' => $isoWeekday,
                    'status' => 'encerrado',
                    'freeSlots' => 0,
                    'totalSlots' => 0,
                    'isToday' => false,
                    'shifts' => [],
                ];
                continue;
            }

            if ($dateStr > $maxDateStr) {
                $days[] = [
                    'day' => $day,
                    'date' => $dateStr,
                    'weekday' => $isoWeekday,
                    'status' => 'sem_turno',
                    'freeSlots' => 0,
                    'totalSlots' => 0,
                    'isToday' => false,
                    'shifts' => [],
                ];
                continue;
            }

            $dayTurnos = array_values(array_filter(
                $turnos,
                static fn (AgendaTurno $t): bool => in_array($isoWeekday, $t->getDiasSemana(), true),
            ));

            if ($dayTurnos === []) {
                $days[] = [
                    'day' => $day,
                    'date' => $dateStr,
                    'weekday' => $isoWeekday,
                    'status' => 'sem_turno',
                    'freeSlots' => 0,
                    'totalSlots' => 0,
                    'isToday' => $dateStr === $todayStr,
                    'shifts' => [],
                ];
                continue;
            }

            $dayTotal = 0;
            $dayFree = 0;
            $dayClosedAll = true;
            $shiftSummaries = [];

            foreach ($dayTurnos as $t) {
                $tId = (int) $t->getId();
                $tServico = $t->getServico();
                $sId = (int) $tServico?->getId();
                $capacity = isset($excecoes["{$tId}:{$dateStr}"])
                    ? $excecoes["{$tId}:{$dateStr}"]->getTotalVagasAjustado()
                    : $t->getTotalVagas();

                $blocks = $this->slotDistributor->distribute($t->getHoraInicioInt(), $t->getHoraFimInt(), $capacity);
                $shiftOpen = 0;
                $shiftFree = 0;
                $shiftClosed = true;

                foreach ($blocks as $block) {
                    foreach ($block['times'] as $time) {
                        if ($this->fechamentoService->isClosed($unidade, $tServico, $date, $time)) {
                            continue;
                        }
                        $shiftClosed = false;
                        $dayClosedAll = false;

                        if ($dateStr === $todayStr && $time <= $nowLocal->format('H:i')) {
                            continue;
                        }

                        $shiftOpen++;
                        $booked = $bookedByDayAndTime[$dateStr]["{$sId}:{$time}"] ?? 0;
                        if ($booked === 0) {
                            $shiftFree++;
                            if ($nextFree === null) {
                                $nextFree = [
                                    'date' => $dateStr,
                                    'time' => $time,
                                    'isToday' => $dateStr === $todayStr,
                                    'servicoId' => $sId,
                                ];
                            }
                        }
                    }
                }

                $dayTotal += $shiftOpen;
                $dayFree += $shiftFree;

                $hours = max(1, $t->getHoraFimInt() - $t->getHoraInicioInt());
                $shiftSummaries[] = [
                    'turnoId' => $tId,
                    'nome' => $t->getNome(),
                    'servicoId' => $sId,
                    'servicoNome' => $tServico?->getNome() ?? '',
                    'localNome' => $t->getLocal()?->getNome(),
                    'horario' => sprintf('%02d:00 – %02d:00', $t->getHoraInicioInt(), $t->getHoraFimInt()),
                    'totalVagas' => $capacity,
                    'vagasPorHora' => round($capacity / $hours, 1),
                    'freeSlots' => $shiftFree,
                    'closed' => $shiftClosed,
                ];
            }

            if ($dayClosedAll) {
                $status = 'fechado';
            } elseif ($dayFree === 0) {
                $status = 'lotado';
            } elseif ($dayFree <= 4 || ($dayTotal > 0 && ($dayFree / $dayTotal) <= 0.25)) {
                $status = 'poucas';
            } else {
                $status = 'livre';
            }

            if ($dayFree > 0) {
                $openDaysCount++;
                $totalFreeSlots += $dayFree;
            }

            $days[] = [
                'day' => $day,
                'date' => $dateStr,
                'weekday' => $isoWeekday,
                'status' => $status,
                'freeSlots' => $dayFree,
                'totalSlots' => $dayTotal,
                'isToday' => $dateStr === $todayStr,
                'shifts' => $shiftSummaries,
            ];
        }

        return [
            'year' => $year,
            'month' => $month,
            'firstWeekday' => (int) $firstDay->format('w'), // 0=Sun..6=Sat
            'days' => $days,
            'kpis' => [
                'openDays' => $openDaysCount,
                'totalFreeSlots' => $totalFreeSlots,
                'nextFree' => $nextFree,
            ],
        ];
    }

    /**
     * Builds the hourly daily grid for a unity, service, and date.
     *
     * @return array<string,mixed>
     */
    public function getDailyGrid(
        UnidadeInterface $unidade,
        ServicoInterface $servico,
        DateTimeImmutable $date,
        ?int $turnoId = null,
    ): array {
        $tz = $unidade->getDateTimeZone();
        $nowLocal = $this->clock->now()->setTimezone($tz);
        $dateStr = $date->format('Y-m-d');
        $todayStr = $nowLocal->format('Y-m-d');
        $isoWeekday = (int) $date->format('N');

        $turnos = array_values(array_filter(
            $this->filterActiveTurnos($unidade, $servico, $turnoId),
            static fn (AgendaTurno $t): bool => in_array($isoWeekday, $t->getDiasSemana(), true),
        ));

        $excecoes = $this->excecaoRepository->mapForUnidadeInRange($unidade, $date, $date);
        $agendamentos = $this->agendamentoRepository->findNonCanceledInRange($unidade, $date, $date, $servico);

        $agIds = array_values(array_filter(array_map(
            static fn (AgendamentoInterface $a): ?int => $a->getId(),
            $agendamentos,
        )));
        $detalhesMap = $this->detalheRepository->mapByAgendamentoIds($agIds);

        /** @var array<string,AgendamentoInterface> $byTime */
        $byTime = [];
        foreach ($agendamentos as $ag) {
            $h = $ag->getHora()?->format('H:i');
            if ($h !== null && !isset($byTime[$h])) {
                $byTime[$h] = $ag;
            }
        }

        $shiftGrids = [];
        $totalSlots = 0;
        $freeSlots = 0;

        foreach ($turnos as $t) {
            $tId = (int) $t->getId();
            $capacity = isset($excecoes["{$tId}:{$dateStr}"])
                ? $excecoes["{$tId}:{$dateStr}"]->getTotalVagasAjustado()
                : $t->getTotalVagas();

            $blocks = $this->slotDistributor->distribute($t->getHoraInicioInt(), $t->getHoraFimInt(), $capacity);
            $renderedBlocks = [];

            foreach ($blocks as $block) {
                $slots = [];
                $blockFree = 0;
                foreach ($block['times'] as $idx => $time) {
                    $closed = $this->fechamentoService->isClosed($unidade, $servico, $date, $time);
                    $ag = $byTime[$time] ?? null;

                    if ($closed) {
                        $slots[] = [
                            'time' => $time,
                            'index' => $idx + 1,
                            'status' => 'fechado',
                            'agendamento' => null,
                        ];
                        continue;
                    }

                    $totalSlots++;
                    if ($ag !== null) {
                        $det = $detalhesMap[(int) $ag->getId()] ?? null;
                        $cliente = $ag->getCliente();
                        $doc = (string) ($cliente?->getDocumento() ?? '');
                        $slots[] = [
                            'time' => $time,
                            'index' => $idx + 1,
                            'status' => 'ocupado',
                            'agendamento' => [
                                'id' => $ag->getId(),
                                'situacao' => $ag->getSituacao(),
                                'statusConfirmacao' => $det?->getStatusConfirmacao()
                                    ?? AgendamentoDetalhe::STATUS_PENDENTE,
                                'pacienteNome' => $cliente?->getNome() ?? '',
                                'pacienteCpf' => $this->cpfNormalizer->format($doc),
                                'prioridadeNome' => $det?->getPrioridade()?->getNome() ?? 'Normal',
                                'prioridadePeso' => $det?->getPrioridade()?->getPeso() ?? 0,
                                'atendimentoId' => $det?->getAtendimentoId(),
                            ],
                        ];
                        continue;
                    }

                    $isPast = $dateStr < $todayStr || ($dateStr === $todayStr && $time <= $nowLocal->format('H:i'));
                    if ($isPast) {
                        $slots[] = [
                            'time' => $time,
                            'index' => $idx + 1,
                            'status' => 'encerrado',
                            'agendamento' => null,
                        ];
                        continue;
                    }

                    $blockFree++;
                    $freeSlots++;
                    $slots[] = [
                        'time' => $time,
                        'index' => $idx + 1,
                        'status' => 'livre',
                        'agendamento' => null,
                    ];
                }

                $renderedBlocks[] = [
                    'hour' => $block['hour'],
                    'label' => $block['label'],
                    'count' => $block['count'],
                    'freeCount' => $blockFree,
                    'slots' => $slots,
                ];
            }

            $shiftGrids[] = [
                'turno' => $t,
                'capacity' => $capacity,
                'isOverridden' => isset($excecoes["{$tId}:{$dateStr}"]),
                'blocks' => $renderedBlocks,
            ];
        }

        return [
            'date' => $dateStr,
            'totalSlots' => $totalSlots,
            'freeSlots' => $freeSlots,
            'shifts' => $shiftGrids,
            'waitlist' => $this->esperaRepository->findForDay($unidade, $servico, $date),
        ];
    }

    /**
     * Books a slot atomically enforcing horizon, same-day cutoff, closure, duplicate-service, and concurrency rules.
     */
    public function bookSlot(
        UnidadeInterface $unidade,
        ServicoInterface $servico,
        AgendaTurno $turno,
        DateTimeImmutable $date,
        string $slotTime,
        ClienteInterface $paciente,
        PrioridadeInterface $prioridade,
        ?Usuario $operator,
        string $observacao = '',
    ): Agendamento {
        $tz = $unidade->getDateTimeZone();
        $nowLocal = $this->clock->now()->setTimezone($tz);
        $dateStr = $date->format('Y-m-d');
        $todayStr = $nowLocal->format('Y-m-d');
        $maxDateStr = $nowLocal->modify('+2 years')->format('Y-m-d');

        if ($dateStr < $todayStr) {
            throw new InvalidArgumentException('error.grade.past_date');
        }
        if ($dateStr > $maxDateStr) {
            throw new InvalidArgumentException('error.grade.horizon_exceeded');
        }
        if ($dateStr === $todayStr && $slotTime <= $nowLocal->format('H:i')) {
            throw new InvalidArgumentException('error.grade.past_slot');
        }
        if ($this->fechamentoService->isClosed($unidade, $servico, $date, $slotTime)) {
            throw new InvalidArgumentException('error.grade.closed');
        }

        // Verify slot belongs to shift on this weekday
        $isoWeekday = (int) $date->format('N');
        if (
            !$turno->isAtivo()
            || $turno->getUnidade()?->getId() !== $unidade->getId()
            || $turno->getServico()?->getId() !== $servico->getId()
            || !in_array($isoWeekday, $turno->getDiasSemana(), true)
        ) {
            throw new InvalidArgumentException('error.grade.invalid_slot');
        }

        $excecao = $this->excecaoRepository->findOneByTurnoAndDate($turno, $date);
        $capacity = $excecao !== null ? $excecao->getTotalVagasAjustado() : $turno->getTotalVagas();
        $blocks = $this->slotDistributor->distribute($turno->getHoraInicioInt(), $turno->getHoraFimInt(), $capacity);

        $matchedBlockHour = null;
        foreach ($blocks as $block) {
            if (in_array($slotTime, $block['times'], true)) {
                $matchedBlockHour = $block['hour'];
                break;
            }
        }
        if ($matchedBlockHour === null) {
            throw new InvalidArgumentException('error.grade.invalid_slot');
        }

        $pacienteId = (int) $paciente->getId();
        $servicoId = (int) $servico->getId();
        if ($this->agendamentoRepository->hasActiveForClienteServicoDate($pacienteId, $servicoId, $date)) {
            throw new InvalidArgumentException('error.grade.duplicate_same_service');
        }

        $existingOnSlot = $this->agendamentoRepository->findActiveInRange(
            $unidade,
            $servico,
            $date,
            $date,
            new DateTime("1970-01-01 {$slotTime}:00"),
            (new DateTime("1970-01-01 {$slotTime}:00"))->modify('+1 minute'),
        );
        if ($existingOnSlot !== []) {
            throw new InvalidArgumentException('error.grade.slot_occupied');
        }

        $agendamento = (new Agendamento())
            ->setUnidade($unidade)
            ->setServico($servico)
            ->setCliente($paciente)
            ->setData(new DateTime($dateStr))
            ->setHora(new DateTime("1970-01-01 {$slotTime}:00"))
            ->setSituacao(AgendamentoInterface::SITUACAO_AGENDADO);

        $detalhe = (new AgendamentoDetalhe())
            ->setAgendamento($agendamento)
            ->setTurno($turno)
            ->setPrioridade($prioridade)
            ->setUsuarioCriacao($operator)
            ->setBlocoHora(new DateTime(sprintf('1970-01-01 %02d:00:00', $matchedBlockHour)))
            ->setTipoOrigem(AgendamentoDetalhe::ORIGEM_AGENDADO)
            ->setCanalOrigem(AgendamentoDetalhe::CANAL_RECEPCAO)
            ->setStatusConfirmacao(AgendamentoDetalhe::STATUS_PENDENTE)
            ->setObservacao(trim($observacao) !== '' ? mb_substr(trim($observacao), 0, 255) : null);

        $this->em->persist($agendamento);
        $this->em->persist($detalhe);
        $this->em->flush();

        $this->mercureService->notificaAgenda($unidade, $dateStr);

        return $agendamento;
    }

    public function cancelBooking(Agendamento $agendamento, UnidadeInterface $unidade): void
    {
        if ($agendamento->getUnidade()?->getId() !== $unidade->getId()) {
            throw new InvalidArgumentException('error.grade.invalid_booking');
        }
        if ($agendamento->getSituacao() !== AgendamentoInterface::SITUACAO_AGENDADO) {
            throw new InvalidArgumentException('error.grade.cannot_cancel');
        }

        $agendamento->setSituacao(AgendamentoDetalhe::SITUACAO_CANCELADO);
        $detalhe = $this->detalheRepository->findByAgendamento($agendamento);
        if ($detalhe !== null) {
            $detalhe->setStatusConfirmacao(AgendamentoDetalhe::STATUS_CANCELADO);
            $this->em->persist($detalhe);
        }

        $this->em->persist($agendamento);
        $this->em->flush();

        $dateStr = $agendamento->getData()?->format('Y-m-d');
        if ($dateStr !== null) {
            $this->mercureService->notificaAgenda($unidade, $dateStr);
        }
    }

    public function adjustDailyCapacity(
        AgendaTurno $turno,
        DateTimeImmutable $date,
        int $newTotalSlots,
        ?string $motivo,
        ?Usuario $operator,
    ): AgendaExcecaoDiaria {
        $unidade = $turno->getUnidade();
        $servico = $turno->getServico();
        if ($unidade === null || $servico === null) {
            throw new InvalidArgumentException('error.turno.service_required');
        }

        // Validate slot count against distributor bounds
        $this->slotDistributor->distribute($turno->getHoraInicioInt(), $turno->getHoraFimInt(), $newTotalSlots);

        $booked = $this->agendamentoRepository->findActiveInRange(
            $unidade,
            $servico,
            $date,
            $date,
            $turno->getHoraInicio(),
            $turno->getHoraFim(),
        );
        if ($newTotalSlots < count($booked)) {
            throw new InvalidArgumentException('error.grade.capacity_below_booked');
        }

        $excecao = $this->excecaoRepository->findOneByTurnoAndDate($turno, $date) ?? (new AgendaExcecaoDiaria())
            ->setUnidade($unidade)
            ->setServico($servico)
            ->setTurno($turno)
            ->setData(new DateTime($date->format('Y-m-d')));

        $excecao
            ->setTotalVagasAjustado($newTotalSlots)
            ->setMotivo(trim((string) $motivo) !== '' ? mb_substr(trim((string) $motivo), 0, 255) : null)
            ->setUsuario($operator);

        $this->em->persist($excecao);
        $this->em->flush();

        $this->mercureService->notificaAgenda($unidade, $date->format('Y-m-d'));

        return $excecao;
    }

    public function addToWaitlist(
        UnidadeInterface $unidade,
        ServicoInterface $servico,
        DateTimeImmutable $date,
        ClienteInterface $paciente,
        ?PrioridadeInterface $prioridade,
        ?string $faixaHoraria,
        ?string $observacao,
    ): AgendaListaEspera {
        $entry = (new AgendaListaEspera())
            ->setUnidade($unidade)
            ->setServico($servico)
            ->setCliente($paciente)
            ->setPrioridade($prioridade)
            ->setData(new DateTime($date->format('Y-m-d')))
            ->setFaixaHoraria(trim((string) $faixaHoraria) ?: null)
            ->setObservacao(trim((string) $observacao) !== '' ? mb_substr(trim((string) $observacao), 0, 255) : null)
            ->setStatus(AgendaListaEspera::STATUS_AGUARDANDO);

        $this->em->persist($entry);
        $this->em->flush();

        $this->mercureService->notificaAgenda($unidade, $date->format('Y-m-d'));

        return $entry;
    }

    /**
     * Searches today's scheduled patients in the unity by name or CPF for reception check-in.
     *
     * @return array<int,array<string,mixed>>
     */
    public function searchTodayForCheckin(UnidadeInterface $unidade, string $term): array
    {
        $tz = $unidade->getDateTimeZone();
        $today = $this->clock->now()->setTimezone($tz);
        $agendamentos = $this->agendamentoRepository->searchForCheckinOnDate($unidade, $today, $term);

        $ids = array_values(array_filter(array_map(
            static fn (AgendamentoInterface $a): ?int => $a->getId(),
            $agendamentos,
        )));
        $detalhes = $this->detalheRepository->mapByAgendamentoIds($ids);

        return array_map(function (AgendamentoInterface $ag) use ($detalhes): array {
            $det = $detalhes[(int) $ag->getId()] ?? null;
            $cliente = $ag->getCliente();
            $doc = (string) ($cliente?->getDocumento() ?? '');
            $bloco = $det?->getBlocoHora()?->format('H:i') ?? ($ag->getHora()?->format('H') . ':00');
            $blocoEnd = sprintf('%02d:00', ((int) substr($bloco, 0, 2)) + 1);

            return [
                'id' => $ag->getId(),
                'situacao' => $ag->getSituacao(),
                'hora' => $ag->getHora()?->format('H:i'),
                'bloco' => "{$bloco} – {$blocoEnd}",
                'servicoId' => $ag->getServico()?->getId(),
                'servicoNome' => $ag->getServico()?->getNome() ?? '',
                'pacienteId' => $cliente?->getId(),
                'pacienteNome' => $cliente?->getNome() ?? '',
                'pacienteCpf' => $this->cpfNormalizer->format($doc),
                'pacienteTelefone' => $this->phoneNormalizer->format($cliente?->getTelefone()),
                'prioridadeId' => $det?->getPrioridade()?->getId(),
                'prioridadeNome' => $det?->getPrioridade()?->getNome() ?? 'Normal',
                'prioridadePeso' => $det?->getPrioridade()?->getPeso() ?? 0,
                'statusConfirmacao' => $det?->getStatusConfirmacao() ?? AgendamentoDetalhe::STATUS_PENDENTE,
                'atendimentoId' => $det?->getAtendimentoId(),
            ];
        }, $agendamentos);
    }

    /**
     * Reception 1-click check-in: issues a NovoSGA ticket aligned to the hourly block (arrival order within block).
     */
    public function checkin(
        Agendamento $agendamento,
        Usuario $operator,
        UnidadeInterface $unidade,
        ?PrioridadeInterface $overridePrioridade = null,
    ): AtendimentoInterface {
        if ($agendamento->getUnidade()?->getId() !== $unidade->getId()) {
            throw new InvalidArgumentException('error.grade.invalid_booking');
        }

        $detalhe = $this->detalheRepository->findByAgendamento($agendamento);
        $prioridade = $overridePrioridade ?? $detalhe?->getPrioridade() ?? $this->defaultNormalPriority();
        if ($prioridade === null) {
            throw new InvalidArgumentException('error.invalid_priority');
        }

        $servico = $agendamento->getServico();
        if ($servico === null) {
            throw new InvalidArgumentException('error.invalid_service');
        }

        $atendimento = $this->atendimentoService->distribuiSenha(
            $unidade,
            $operator,
            $servico,
            $prioridade,
            $agendamento->getCliente(),
            $agendamento,
        );

        // Normalize dataAgendamento to start of hourly block (UTC) -> order of arrival within the block
        $tz = $unidade->getDateTimeZone();
        $dateStr = $agendamento->getData()?->format('Y-m-d') ?? $this->clock->now()->setTimezone($tz)->format('Y-m-d');
        $blockHour = $detalhe?->getBlocoHora()?->format('H:00')
            ?? ($agendamento->getHora()?->format('H') . ':00');
        $blockLocal = DateTimeImmutable::createFromFormat('Y-m-d H:i', "{$dateStr} {$blockHour}", $tz);
        if ($blockLocal !== false && $atendimento instanceof Atendimento) {
            $atendimento->setDataAgendamento($blockLocal->setTimezone(new DateTimeZone('UTC')));
            $this->em->persist($atendimento);
        }

        if ($detalhe !== null) {
            $detalhe
                ->setPrioridade($prioridade)
                ->setStatusConfirmacao(AgendamentoDetalhe::STATUS_CHECKIN_REALIZADO)
                ->setAtendimentoId($atendimento->getId());
            $this->em->persist($detalhe);
        }

        $this->em->flush();
        $this->mercureService->notificaAgenda($unidade, $dateStr);

        return $atendimento;
    }

    /**
     * Walk-in / spontaneous demand exception when allowed in Extra Modules settings.
     */
    public function issueSpontaneousTicket(
        UnidadeInterface $unidade,
        ServicoInterface $servico,
        PrioridadeInterface $prioridade,
        ClienteInterface $paciente,
        Usuario $operator,
    ): AtendimentoInterface {
        if (!$this->extraModulesSettings->load()->allowSpontaneousDemand) {
            throw new InvalidArgumentException('error.grade.spontaneous_disabled');
        }

        return $this->atendimentoService->distribuiSenha(
            $unidade,
            $operator,
            $servico,
            $prioridade,
            $paciente,
            null,
        );
    }

    /**
     * Returns available (free) slots for a given date/service grouped by period: Manhã, Tarde, Noite.
     *
     * @return array{
     *     date: string,
     *     manha: array<int,array{time:string,turnoId:int,turnoNome:string,index:int}>,
     *     tarde: array<int,array{time:string,turnoId:int,turnoNome:string,index:int}>,
     *     noite: array<int,array{time:string,turnoId:int,turnoNome:string,index:int}>,
     *     totalFree: int,
     * }
     */
    public function getAvailableDayPeriods(
        UnidadeInterface $unidade,
        ServicoInterface $servico,
        DateTimeImmutable $date,
    ): array {
        $grid = $this->getDailyGrid($unidade, $servico, $date);
        $manha = [];
        $tarde = [];
        $noite = [];

        foreach ($grid['shifts'] as $shift) {
            /** @var AgendaTurno $turno */
            $turno = $shift['turno'];
            $turnoId = (int) $turno->getId();
            $turnoNome = (string) $turno->getNome();

            foreach ($shift['blocks'] as $block) {
                $hour = (int) $block['hour'];
                foreach ($block['slots'] as $slot) {
                    if ($slot['status'] !== 'livre') {
                        continue;
                    }
                    $item = [
                        'time' => (string) $slot['time'],
                        'turnoId' => $turnoId,
                        'turnoNome' => $turnoNome,
                        'index' => (int) $slot['index'],
                    ];
                    if ($hour < 12) {
                        $manha[] = $item;
                    } elseif ($hour < 18) {
                        $tarde[] = $item;
                    } else {
                        $noite[] = $item;
                    }
                }
            }
        }

        return [
            'date' => $date->format('Y-m-d'),
            'manha' => $manha,
            'tarde' => $tarde,
            'noite' => $noite,
            'totalFree' => count($manha) + count($tarde) + count($noite),
        ];
    }

    /**
     * Automatic reschedule / return booking:
     * - If $sourceAgendamento is pending ('agendado'), cancels it (releasing today's slot) and books the new slot.
     * - If $sourceAgendamento is already confirmed ('confirmado') or null, keeps today intact and books a return slot.
     *
     * @return array{mode: 'reagendado'|'retorno', agendamento: Agendamento}
     */
    public function rescheduleOrScheduleReturn(
        UnidadeInterface $unidade,
        ServicoInterface $servico,
        AgendaTurno $turno,
        DateTimeImmutable $date,
        string $slotTime,
        ClienteInterface $paciente,
        ?PrioridadeInterface $prioridade,
        ?Usuario $operator,
        ?Agendamento $sourceAgendamento = null,
    ): array {
        $effectivePriority = $prioridade ?? $this->defaultNormalPriority();
        if ($effectivePriority === null) {
            throw new InvalidArgumentException('error.invalid_priority');
        }

        $isReschedule = $sourceAgendamento !== null
            && $sourceAgendamento->getUnidade()?->getId() === $unidade->getId()
            && $sourceAgendamento->getSituacao() === Agendamento::SITUACAO_AGENDADO;

        $oldDateStr = $isReschedule ? $sourceAgendamento->getData()?->format('Y-m-d') : null;

        /** @var Agendamento $created */
        $created = $this->em->wrapInTransaction(function () use (
            $isReschedule,
            $sourceAgendamento,
            $unidade,
            $servico,
            $turno,
            $date,
            $slotTime,
            $paciente,
            $effectivePriority,
            $operator,
        ): Agendamento {
            if ($isReschedule) {
                $sourceAgendamento->setSituacao('cancelado');
                $this->em->persist($sourceAgendamento);
                $det = $this->detalheRepository->findByAgendamento($sourceAgendamento);
                if ($det !== null) {
                    $det->setStatusConfirmacao(AgendamentoDetalhe::STATUS_REAGENDADO);
                    $this->em->persist($det);
                }
                $this->em->flush();
            }

            return $this->bookSlot(
                $unidade,
                $servico,
                $turno,
                $date,
                $slotTime,
                $paciente,
                $effectivePriority,
                $operator,
                $isReschedule ? 'Reagendado pela recepção/triagem' : 'Retorno agendado pela recepção/triagem',
            );
        });

        if ($oldDateStr !== null && $oldDateStr !== $date->format('Y-m-d')) {
            $this->mercureService->notificaAgenda($unidade, $oldDateStr);
        }

        return [
            'mode' => $isReschedule ? 'reagendado' : 'retorno',
            'agendamento' => $created,
        ];
    }

    /** @return AgendaTurno[] */
    private function filterActiveTurnos(
        UnidadeInterface $unidade,
        ?ServicoInterface $servico,
        ?int $turnoId,
    ): array {
        return array_values(array_filter(
            $this->turnoRepository->findByUnidade($unidade),
            static function (AgendaTurno $t) use ($servico, $turnoId): bool {
                if (!$t->isAtivo()) {
                    return false;
                }
                if ($servico !== null && $t->getServico()?->getId() !== $servico->getId()) {
                    return false;
                }
                if ($turnoId !== null && $turnoId > 0 && $t->getId() !== $turnoId) {
                    return false;
                }

                return true;
            },
        ));
    }

    private function defaultNormalPriority(): ?PrioridadeInterface
    {
        $ativas = $this->prioridadeRepository->findAtivas();
        foreach ($ativas as $p) {
            if ($p->getPeso() === 0) {
                return $p;
            }
        }

        return $ativas[0] ?? null;
    }
}
