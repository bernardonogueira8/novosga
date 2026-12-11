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

namespace App\Entity;

use App\EventListener\TimestampableEntityListener;
use App\Repository\AgendaListaEsperaRepository;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Novosga\Entity\ClienteInterface;
use Novosga\Entity\PrioridadeInterface;
use Novosga\Entity\ServicoInterface;
use Novosga\Entity\UnidadeInterface;

/**
 * Waitlist / walk-in encaixe entry when a shift is full.
 */
#[ORM\Entity(repositoryClass: AgendaListaEsperaRepository::class)]
#[ORM\EntityListeners([TimestampableEntityListener::class])]
#[ORM\Table(name: 'agenda_lista_espera')]
class AgendaListaEspera implements TimestampableEntityInterface
{
    use TimestampableEntityTrait;

    public const STATUS_AGUARDANDO = 'AGUARDANDO';
    public const STATUS_ENCAIXADO = 'ENCAIXADO';
    public const STATUS_CANCELADO = 'CANCELADO';

    #[ORM\Id]
    #[ORM\Column]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Unidade::class)]
    #[ORM\JoinColumn(nullable: false)]
    private ?UnidadeInterface $unidade = null;

    #[ORM\ManyToOne(targetEntity: Servico::class)]
    #[ORM\JoinColumn(nullable: false)]
    private ?ServicoInterface $servico = null;

    #[ORM\ManyToOne(targetEntity: Cliente::class)]
    #[ORM\JoinColumn(nullable: false)]
    private ?ClienteInterface $cliente = null;

    #[ORM\ManyToOne(targetEntity: Prioridade::class)]
    private ?PrioridadeInterface $prioridade = null;

    #[ORM\Column(type: Types::DATE_MUTABLE)]
    private ?DateTimeInterface $data = null;

    #[ORM\Column(length: 40, nullable: true)]
    private ?string $faixaHoraria = null;

    #[ORM\Column(length: 30)]
    private string $status = self::STATUS_AGUARDANDO;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $observacao = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUnidade(): ?UnidadeInterface
    {
        return $this->unidade;
    }

    public function setUnidade(?UnidadeInterface $unidade): static
    {
        $this->unidade = $unidade;

        return $this;
    }

    public function getServico(): ?ServicoInterface
    {
        return $this->servico;
    }

    public function setServico(?ServicoInterface $servico): static
    {
        $this->servico = $servico;

        return $this;
    }

    public function getCliente(): ?ClienteInterface
    {
        return $this->cliente;
    }

    public function setCliente(?ClienteInterface $cliente): static
    {
        $this->cliente = $cliente;

        return $this;
    }

    public function getPrioridade(): ?PrioridadeInterface
    {
        return $this->prioridade;
    }

    public function setPrioridade(?PrioridadeInterface $prioridade): static
    {
        $this->prioridade = $prioridade;

        return $this;
    }

    public function getData(): ?DateTimeInterface
    {
        return $this->data;
    }

    public function setData(?DateTimeInterface $data): static
    {
        $this->data = $data;

        return $this;
    }

    public function getFaixaHoraria(): ?string
    {
        return $this->faixaHoraria;
    }

    public function setFaixaHoraria(?string $faixaHoraria): static
    {
        $this->faixaHoraria = $faixaHoraria;

        return $this;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function setStatus(string $status): static
    {
        $this->status = $status;

        return $this;
    }

    public function getObservacao(): ?string
    {
        return $this->observacao;
    }

    public function setObservacao(?string $observacao): static
    {
        $this->observacao = $observacao;

        return $this;
    }
}
