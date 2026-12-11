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
use App\Repository\AgendamentoDetalheRepository;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Novosga\Entity\AgendamentoInterface;
use Novosga\Entity\PrioridadeInterface;

/**
 * Satellite metadata for hospital detailed scheduling linked 1:1 to NovoSGA Agendamento.
 */
#[ORM\Entity(repositoryClass: AgendamentoDetalheRepository::class)]
#[ORM\EntityListeners([TimestampableEntityListener::class])]
#[ORM\Table(name: 'agendamento_detalhes')]
class AgendamentoDetalhe implements TimestampableEntityInterface
{
    use TimestampableEntityTrait;

    public const ORIGEM_AGENDADO = 'AGENDADO';
    public const ORIGEM_ENCAIXE = 'ENCAIXE';
    public const ORIGEM_DEMANDA_ESPONTANEA = 'DEMANDA_ESPONTANEA';

    public const CANAL_RECEPCAO = 'RECEPCAO';
    public const CANAL_WHATSAPP = 'WHATSAPP';
    public const CANAL_API = 'API';

    public const STATUS_PENDENTE = 'PENDENTE';
    public const STATUS_CONFIRMADO_PACIENTE = 'CONFIRMADO_PACIENTE';
    public const STATUS_REAGENDADO = 'REAGENDADO';
    public const STATUS_CANCELADO = 'CANCELADO';
    public const STATUS_CHECKIN_REALIZADO = 'CHECKIN_REALIZADO';

    public const SITUACAO_CANCELADO = 'cancelado';

    #[ORM\Id]
    #[ORM\Column]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    private ?int $id = null;

    #[ORM\OneToOne(targetEntity: Agendamento::class)]
    #[ORM\JoinColumn(nullable: false, unique: true, onDelete: 'CASCADE')]
    private ?AgendamentoInterface $agendamento = null;

    #[ORM\ManyToOne(targetEntity: AgendaTurno::class)]
    private ?AgendaTurno $turno = null;

    #[ORM\ManyToOne(targetEntity: Prioridade::class)]
    private ?PrioridadeInterface $prioridade = null;

    #[ORM\ManyToOne(targetEntity: Usuario::class)]
    private ?Usuario $usuarioCriacao = null;

    #[ORM\Column(nullable: true)]
    private ?int $atendimentoId = null;

    #[ORM\Column(type: Types::TIME_MUTABLE)]
    private ?DateTimeInterface $blocoHora = null;

    #[ORM\Column(length: 30)]
    private string $tipoOrigem = self::ORIGEM_AGENDADO;

    #[ORM\Column(length: 30)]
    private string $canalOrigem = self::CANAL_RECEPCAO;

    #[ORM\Column(length: 30)]
    private string $statusConfirmacao = self::STATUS_PENDENTE;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $observacao = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getAgendamento(): ?AgendamentoInterface
    {
        return $this->agendamento;
    }

    public function setAgendamento(?AgendamentoInterface $agendamento): static
    {
        $this->agendamento = $agendamento;

        return $this;
    }

    public function getTurno(): ?AgendaTurno
    {
        return $this->turno;
    }

    public function setTurno(?AgendaTurno $turno): static
    {
        $this->turno = $turno;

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

    public function getUsuarioCriacao(): ?Usuario
    {
        return $this->usuarioCriacao;
    }

    public function setUsuarioCriacao(?Usuario $usuarioCriacao): static
    {
        $this->usuarioCriacao = $usuarioCriacao;

        return $this;
    }

    public function getAtendimentoId(): ?int
    {
        return $this->atendimentoId;
    }

    public function setAtendimentoId(?int $atendimentoId): static
    {
        $this->atendimentoId = $atendimentoId;

        return $this;
    }

    public function getBlocoHora(): ?DateTimeInterface
    {
        return $this->blocoHora;
    }

    public function setBlocoHora(?DateTimeInterface $blocoHora): static
    {
        $this->blocoHora = $blocoHora;

        return $this;
    }

    public function getTipoOrigem(): string
    {
        return $this->tipoOrigem;
    }

    public function setTipoOrigem(string $tipoOrigem): static
    {
        $this->tipoOrigem = $tipoOrigem;

        return $this;
    }

    public function getCanalOrigem(): string
    {
        return $this->canalOrigem;
    }

    public function setCanalOrigem(string $canalOrigem): static
    {
        $this->canalOrigem = $canalOrigem;

        return $this;
    }

    public function getStatusConfirmacao(): string
    {
        return $this->statusConfirmacao;
    }

    public function setStatusConfirmacao(string $statusConfirmacao): static
    {
        $this->statusConfirmacao = $statusConfirmacao;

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
