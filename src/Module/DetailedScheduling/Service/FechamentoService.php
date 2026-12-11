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
use App\Entity\Usuario;
use App\Module\DetailedScheduling\Exception\FechamentoConflictException;
use App\Repository\AgendaFechamentoRepository;
use App\Repository\AgendamentoRepository;
use DateTime;
use DateTimeInterface;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Novosga\Entity\AgendamentoInterface;
use Novosga\Entity\ServicoInterface;
use Novosga\Entity\UnidadeInterface;

/**
 * Rules for closing (blocking) the schedule: validation, conflict detection, holidays import.
 */
class FechamentoService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AgendaFechamentoRepository $repository,
        private readonly AgendamentoRepository $agendamentoRepository,
        private readonly HolidayCalendar $holidayCalendar,
    ) {
    }

    public static function parseDate(?string $value): ?DateTime
    {
        $date = DateTime::createFromFormat('!Y-m-d', trim((string) $value));

        return $date !== false && $date->format('Y-m-d') === trim((string) $value) ? $date : null;
    }

    public static function parseTime(?string $value): ?DateTime
    {
        $time = DateTime::createFromFormat('!H:i', trim((string) $value));

        return $time !== false ? $time : null;
    }

    /** @return AgendaFechamento[] */
    public function listUpcoming(UnidadeInterface $unidade, DateTimeInterface $from): array
    {
        return $this->repository->findUpcomingForUnidade($unidade, $from);
    }

    public function find(int $id): ?AgendaFechamento
    {
        $fechamento = $this->repository->find($id);

        return $fechamento !== null && $fechamento->getDeletedAt() === null ? $fechamento : null;
    }

    /**
     * @throws InvalidArgumentException with a translation key as message
     */
    public function validate(AgendaFechamento $f): void
    {
        $inicio = $f->getDataInicio();
        $fim = $f->getDataFim();
        if ($inicio === null || $fim === null || $fim < $inicio) {
            throw new InvalidArgumentException('error.fechamento.invalid_period');
        }

        switch ($f->getAbrangencia()) {
            case AgendaFechamento::ABRANGENCIA_DIA_INTEIRO:
                $f->setTurno(null)->setHoraInicio(null)->setHoraFim(null);
                break;
            case AgendaFechamento::ABRANGENCIA_TURNO:
                if ($f->getTurno() === null) {
                    throw new InvalidArgumentException('error.fechamento.turno_required');
                }
                $f->setHoraInicio($f->getTurno()->getHoraInicio())->setHoraFim($f->getTurno()->getHoraFim());
                $f->setServico($f->getTurno()->getServico());
                break;
            case AgendaFechamento::ABRANGENCIA_HORARIO:
                $hi = $f->getHoraInicio();
                $hf = $f->getHoraFim();
                if ($hi === null || $hf === null || $hf <= $hi) {
                    throw new InvalidArgumentException('error.fechamento.invalid_hours');
                }
                $f->setTurno(null);
                break;
            default:
                throw new InvalidArgumentException('error.fechamento.invalid_scope');
        }

        $motivos = [
            AgendaFechamento::MOTIVO_FERIADO,
            AgendaFechamento::MOTIVO_PONTO_FACULTATIVO,
            AgendaFechamento::MOTIVO_INVENTARIO,
            AgendaFechamento::MOTIVO_OUTROS,
        ];
        if (!in_array($f->getMotivoTipo(), $motivos, true)) {
            throw new InvalidArgumentException('error.fechamento.reason_required');
        }

        if ($f->getMotivoTipo() === AgendaFechamento::MOTIVO_OUTROS) {
            $outros = trim((string) $f->getMotivoOutros());
            if ($outros === '') {
                throw new InvalidArgumentException('error.fechamento.reason_required');
            }
            $f->setMotivoOutros(mb_substr($outros, 0, 255));
        } else {
            $f->setMotivoOutros(null);
        }
    }

    /**
     * Scheduled patients that would be affected by this closure.
     *
     * @return AgendamentoInterface[]
     */
    public function findConflicts(AgendaFechamento $f): array
    {
        $partial = $f->getAbrangencia() !== AgendaFechamento::ABRANGENCIA_DIA_INTEIRO;

        return $this->agendamentoRepository->findActiveInRange(
            $f->getUnidade(),
            $f->getServico(),
            $f->getDataInicio() ?? new DateTime('1970-01-01'),
            $f->getDataFim() ?? new DateTime('1970-01-01'),
            $partial ? $f->getHoraInicio() : null,
            $partial ? $f->getHoraFim() : null,
        );
    }

    /**
     * @throws InvalidArgumentException with a translation key as message
     * @throws FechamentoConflictException when scheduled patients exist in the range (v1 rule)
     */
    public function create(AgendaFechamento $f, ?Usuario $usuario): AgendaFechamento
    {
        $this->validate($f);

        $conflicts = $this->findConflicts($f);
        if ($conflicts !== []) {
            throw new FechamentoConflictException($conflicts);
        }

        $f->setUsuarioCriacao($usuario);
        $this->em->persist($f);
        $this->em->flush();

        return $f;
    }

    public function reopen(AgendaFechamento $f): void
    {
        $this->em->remove($f);
        $this->em->flush();
    }

    /**
     * Tells whether a date (and optionally a time of day, "H:i") is closed for a unity/service.
     */
    public function isClosed(
        UnidadeInterface $unidade,
        ?ServicoInterface $servico,
        DateTimeInterface $date,
        ?string $time = null,
    ): bool {
        $minutes = null;
        if ($time !== null && ($parsed = self::parseTime($time)) !== null) {
            $minutes = ((int) $parsed->format('G')) * 60 + (int) $parsed->format('i');
        }

        foreach ($this->repository->findCoveringDate($unidade, $date) as $f) {
            $fServico = $f->getServico();
            if ($fServico !== null && $servico !== null && $fServico->getId() !== $servico->getId()) {
                continue;
            }
            if ($fServico !== null && $servico === null) {
                continue;
            }

            if ($f->getAbrangencia() === AgendaFechamento::ABRANGENCIA_DIA_INTEIRO) {
                return true;
            }

            if ($minutes === null) {
                continue;
            }

            $hi = $f->getHoraInicio();
            $hf = $f->getHoraFim();
            if ($hi === null || $hf === null) {
                continue;
            }
            $start = ((int) $hi->format('G')) * 60 + (int) $hi->format('i');
            $end = ((int) $hf->format('G')) * 60 + (int) $hf->format('i');
            if ($minutes >= $start && $minutes < $end) {
                return true;
            }
        }

        return false;
    }

    /**
     * Imports selected holidays of a year as whole-day closures. Idempotent per unity/date.
     *
     * @param string[] $dates ISO dates (Y-m-d) selected by the user
     * @return array{created:int,skipped:int,blocked:array<string,int>}
     */
    public function importHolidays(int $year, ?UnidadeInterface $unidade, array $dates, ?Usuario $usuario): array
    {
        $selected = array_flip($dates);
        $created = 0;
        $skipped = 0;
        $blocked = [];

        foreach ($this->holidayCalendar->forYear($year) as $holiday) {
            if (!isset($selected[$holiday['date']])) {
                continue;
            }

            $date = self::parseDate($holiday['date']);
            if ($date === null) {
                continue;
            }

            $exists = false;
            foreach ($this->repository->findActiveByDate($date, $unidade) as $existing) {
                if (
                    $existing->getAbrangencia() === AgendaFechamento::ABRANGENCIA_DIA_INTEIRO
                    && $existing->getServico() === null
                ) {
                    $exists = true;
                    break;
                }
            }
            if ($exists) {
                $skipped++;
                continue;
            }

            $f = (new AgendaFechamento())
                ->setUnidade($unidade)
                ->setDataInicio($date)
                ->setDataFim(clone $date)
                ->setAbrangencia(AgendaFechamento::ABRANGENCIA_DIA_INTEIRO)
                ->setMotivoTipo($holiday['motivo'])
                ->setObservacao($holiday['name'])
                ->setOrigem(AgendaFechamento::ORIGEM_IMPORTACAO)
                ->setUsuarioCriacao($usuario);

            $conflicts = $this->findConflicts($f);
            if ($conflicts !== []) {
                $blocked[$holiday['date']] = count($conflicts);
                continue;
            }

            $this->em->persist($f);
            $created++;
        }

        $this->em->flush();

        return ['created' => $created, 'skipped' => $skipped, 'blocked' => $blocked];
    }
}
