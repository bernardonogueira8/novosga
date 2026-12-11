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

namespace App\Repository;

use App\Entity\AgendaExcecaoDiaria;
use App\Entity\AgendaTurno;
use DateTimeInterface;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Novosga\Entity\UnidadeInterface;

/**
 * @extends ServiceEntityRepository<AgendaExcecaoDiaria>
 */
class AgendaExcecaoDiariaRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AgendaExcecaoDiaria::class);
    }

    public function findOneByTurnoAndDate(AgendaTurno $turno, DateTimeInterface $date): ?AgendaExcecaoDiaria
    {
        return $this
            ->createQueryBuilder('e')
            ->where('e.turno = :turno')
            ->andWhere('e.data = :data')
            ->setParameter('turno', $turno)
            ->setParameter('data', $date->format('Y-m-d'))
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * @return array<string,AgendaExcecaoDiaria> keyed by "{turnoId}:{Y-m-d}"
     */
    public function mapForUnidadeInRange(
        UnidadeInterface $unidade,
        DateTimeInterface $start,
        DateTimeInterface $end,
    ): array {
        /** @var AgendaExcecaoDiaria[] $rows */
        $rows = $this
            ->createQueryBuilder('e')
            ->where('e.unidade = :unidade')
            ->andWhere('e.data >= :start AND e.data <= :end')
            ->setParameter('unidade', $unidade)
            ->setParameter('start', $start->format('Y-m-d'))
            ->setParameter('end', $end->format('Y-m-d'))
            ->getQuery()
            ->getResult();

        $map = [];
        foreach ($rows as $row) {
            $turnoId = $row->getTurno()?->getId();
            $date = $row->getData()?->format('Y-m-d');
            if ($turnoId !== null && $date !== null) {
                $map["{$turnoId}:{$date}"] = $row;
            }
        }

        return $map;
    }
}
