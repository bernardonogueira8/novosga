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

use App\Entity\AgendamentoDetalhe;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Novosga\Entity\AgendamentoInterface;

/**
 * @extends ServiceEntityRepository<AgendamentoDetalhe>
 */
class AgendamentoDetalheRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AgendamentoDetalhe::class);
    }

    public function findByAgendamento(AgendamentoInterface $agendamento): ?AgendamentoDetalhe
    {
        return $this->findOneBy(['agendamento' => $agendamento]);
    }

    /**
     * @param int[] $agendamentoIds
     * @return array<int,AgendamentoDetalhe> indexed by agendamento_id
     */
    public function mapByAgendamentoIds(array $agendamentoIds): array
    {
        if ($agendamentoIds === []) {
            return [];
        }

        /** @var AgendamentoDetalhe[] $rows */
        $rows = $this
            ->createQueryBuilder('d')
            ->join('d.agendamento', 'a')
            ->leftJoin('d.prioridade', 'p')
            ->addSelect('a', 'p')
            ->where('a.id IN (:ids)')
            ->setParameter('ids', $agendamentoIds)
            ->getQuery()
            ->getResult();

        $map = [];
        foreach ($rows as $row) {
            $id = $row->getAgendamento()?->getId();
            if ($id !== null) {
                $map[$id] = $row;
            }
        }

        return $map;
    }
}
