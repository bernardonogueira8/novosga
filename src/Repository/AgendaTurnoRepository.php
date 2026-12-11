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

use App\Entity\AgendaTurno;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Novosga\Entity\UnidadeInterface;

/**
 * @extends ServiceEntityRepository<AgendaTurno>
 */
class AgendaTurnoRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AgendaTurno::class);
    }

    /** @return AgendaTurno[] */
    public function findByUnidade(UnidadeInterface $unidade): array
    {
        return $this
            ->createQueryBuilder('t')
            ->join('t.servico', 's')
            ->where('t.unidade = :unidade')
            ->andWhere('t.deletedAt IS NULL')
            ->setParameter('unidade', $unidade)
            ->orderBy('s.nome', 'ASC')
            ->addOrderBy('t.horaInicio', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Active shifts of the same unity/service (candidates for overlap checking).
     *
     * @return AgendaTurno[]
     */
    public function findActiveSiblings(AgendaTurno $turno): array
    {
        $qb = $this
            ->createQueryBuilder('t')
            ->where('t.unidade = :unidade')
            ->andWhere('t.servico = :servico')
            ->andWhere('t.ativo = TRUE')
            ->andWhere('t.deletedAt IS NULL')
            ->setParameter('unidade', $turno->getUnidade())
            ->setParameter('servico', $turno->getServico());

        if ($turno->getId() !== null) {
            $qb->andWhere('t.id <> :id')->setParameter('id', $turno->getId());
        }

        return $qb->getQuery()->getResult();
    }
}
