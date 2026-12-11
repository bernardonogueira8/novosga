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

use App\Entity\AgendaListaEspera;
use DateTimeInterface;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Novosga\Entity\ServicoInterface;
use Novosga\Entity\UnidadeInterface;

/**
 * @extends ServiceEntityRepository<AgendaListaEspera>
 */
class AgendaListaEsperaRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AgendaListaEspera::class);
    }

    /** @return AgendaListaEspera[] */
    public function findForDay(UnidadeInterface $unidade, ServicoInterface $servico, DateTimeInterface $date): array
    {
        return $this
            ->createQueryBuilder('w')
            ->join('w.cliente', 'c')
            ->addSelect('c')
            ->where('w.unidade = :unidade')
            ->andWhere('w.servico = :servico')
            ->andWhere('w.data = :data')
            ->andWhere('w.status = :status')
            ->setParameter('unidade', $unidade)
            ->setParameter('servico', $servico)
            ->setParameter('data', $date->format('Y-m-d'))
            ->setParameter('status', AgendaListaEspera::STATUS_AGUARDANDO)
            ->orderBy('w.createdAt', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
