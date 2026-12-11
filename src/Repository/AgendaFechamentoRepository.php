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

use App\Entity\AgendaFechamento;
use DateTimeInterface;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Novosga\Entity\UnidadeInterface;

/**
 * @extends ServiceEntityRepository<AgendaFechamento>
 */
class AgendaFechamentoRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AgendaFechamento::class);
    }

    /**
     * Closures visible to a unity (its own + "all unities") that end on/after $from.
     *
     * @return AgendaFechamento[]
     */
    public function findUpcomingForUnidade(UnidadeInterface $unidade, DateTimeInterface $from): array
    {
        return $this
            ->createQueryBuilder('f')
            ->where('(f.unidade = :unidade OR f.unidade IS NULL)')
            ->andWhere('f.dataFim >= :from')
            ->andWhere('f.deletedAt IS NULL')
            ->setParameter('unidade', $unidade)
            ->setParameter('from', $from->format('Y-m-d'))
            ->orderBy('f.dataInicio', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Active closures that cover a given date for a unity.
     *
     * @return AgendaFechamento[]
     */
    public function findCoveringDate(UnidadeInterface $unidade, DateTimeInterface $date): array
    {
        return $this
            ->createQueryBuilder('f')
            ->where('(f.unidade = :unidade OR f.unidade IS NULL)')
            ->andWhere('f.dataInicio <= :date AND f.dataFim >= :date')
            ->andWhere('f.deletedAt IS NULL')
            ->setParameter('unidade', $unidade)
            ->setParameter('date', $date->format('Y-m-d'))
            ->getQuery()
            ->getResult();
    }

    /** @return AgendaFechamento[] */
    public function findActiveByDate(DateTimeInterface $date, ?UnidadeInterface $unidade): array
    {
        $qb = $this
            ->createQueryBuilder('f')
            ->where('f.dataInicio <= :date AND f.dataFim >= :date')
            ->andWhere('f.deletedAt IS NULL')
            ->setParameter('date', $date->format('Y-m-d'));

        if ($unidade === null) {
            $qb->andWhere('f.unidade IS NULL');
        } else {
            $qb->andWhere('f.unidade = :unidade')->setParameter('unidade', $unidade);
        }

        return $qb->getQuery()->getResult();
    }
}
