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

use App\Entity\AgendaTurno;
use App\Repository\AgendaTurnoRepository;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Novosga\Entity\UnidadeInterface;

/**
 * Business rules for shifts (turnos) and their automatic hourly grid.
 */
class AgendaTurnoService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AgendaTurnoRepository $repository,
        private readonly SlotDistributor $distributor,
    ) {
    }

    /** @return AgendaTurno[] */
    public function listByUnidade(UnidadeInterface $unidade): array
    {
        return $this->repository->findByUnidade($unidade);
    }

    public function findInUnidade(int $id, UnidadeInterface $unidade): ?AgendaTurno
    {
        $turno = $this->repository->find($id);
        if ($turno === null || $turno->getDeletedAt() !== null) {
            return null;
        }

        return $turno->getUnidade()?->getId() === $unidade->getId() ? $turno : null;
    }

    /**
     * @throws InvalidArgumentException with a translation key as message
     */
    public function save(AgendaTurno $turno): void
    {
        $this->validate($turno);

        $this->em->persist($turno);
        $this->em->flush();
    }

    public function remove(AgendaTurno $turno): void
    {
        $this->em->remove($turno);
        $this->em->flush();
    }

    /**
     * @return array<int,array{hour:int,label:string,count:int,times:string[]}>
     */
    public function slotsFor(AgendaTurno $turno): array
    {
        return $this->distributor->distribute(
            $turno->getHoraInicioInt(),
            $turno->getHoraFimInt(),
            $turno->getTotalVagas(),
        );
    }

    /**
     * @throws InvalidArgumentException with a translation key as message
     */
    public function validate(AgendaTurno $turno): void
    {
        if ($turno->getUnidade() === null || $turno->getServico() === null) {
            throw new InvalidArgumentException('error.turno.service_required');
        }

        $nome = trim($turno->getNome());
        if ($nome === '' || mb_strlen($nome) > 60) {
            throw new InvalidArgumentException('error.turno.invalid_name');
        }
        $turno->setNome($nome);

        $days = $turno->getDiasSemana();
        if ($days === [] || array_filter($days, static fn (int $d): bool => $d < 1 || $d > 7) !== []) {
            throw new InvalidArgumentException('error.turno.invalid_days');
        }

        $inicio = $turno->getHoraInicio();
        $fim = $turno->getHoraFim();
        if ($inicio === null || $fim === null || $inicio->format('i') !== '00' || $fim->format('i') !== '00') {
            throw new InvalidArgumentException('error.turno.invalid_hours');
        }

        // validates hours range and vacancies per hour (throws on error)
        $this->slotsFor($turno);

        if ($turno->isAtivo()) {
            foreach ($this->repository->findActiveSiblings($turno) as $other) {
                $sharesDay = array_intersect($turno->getDiasSemana(), $other->getDiasSemana()) !== [];
                $overlaps = $turno->getHoraInicioInt() < $other->getHoraFimInt()
                    && $other->getHoraInicioInt() < $turno->getHoraFimInt();

                if ($sharesDay && $overlaps) {
                    throw new InvalidArgumentException('error.turno.overlap');
                }
            }
        }
    }
}
