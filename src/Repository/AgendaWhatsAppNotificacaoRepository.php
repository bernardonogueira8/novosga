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

use App\Entity\AgendaWhatsAppNotificacao;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Novosga\Entity\AgendamentoInterface;

/**
 * @extends ServiceEntityRepository<AgendaWhatsAppNotificacao>
 */
class AgendaWhatsAppNotificacaoRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AgendaWhatsAppNotificacao::class);
    }

    public function existsForAgendamentoAndTipo(AgendamentoInterface $agendamento, string $tipo): bool
    {
        return $this->findOneBy([
            'agendamento' => $agendamento,
            'tipo' => $tipo,
        ]) !== null;
    }

    /** @return AgendaWhatsAppNotificacao[] */
    public function findRecent(int $limit = 50): array
    {
        return $this->createQueryBuilder('n')
            ->leftJoin('n.agendamento', 'a')->addSelect('a')
            ->leftJoin('a.cliente', 'c')->addSelect('c')
            ->leftJoin('a.servico', 's')->addSelect('s')
            ->orderBy('n.id', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }
}
