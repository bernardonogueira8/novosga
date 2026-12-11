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
use App\Repository\AgendaWhatsAppSessaoRepository;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Novosga\Entity\AgendamentoInterface;

/**
 * Conversational state machine session per patient WhatsApp phone number.
 */
#[ORM\Entity(repositoryClass: AgendaWhatsAppSessaoRepository::class)]
#[ORM\EntityListeners([TimestampableEntityListener::class])]
#[ORM\Table(name: 'agenda_whatsapp_sessoes')]
class AgendaWhatsAppSessao implements TimestampableEntityInterface
{
    use TimestampableEntityTrait;

    public const ESTADO_AGUARDANDO_ACAO = 'AGUARDANDO_ACAO';
    public const ESTADO_ESCOLHENDO_DIA = 'ESCOLHENDO_DIA';
    public const ESTADO_ESCOLHENDO_HORARIO = 'ESCOLHENDO_HORARIO';
    public const ESTADO_CONFIRMANDO_TROCA = 'CONFIRMANDO_TROCA';
    public const ESTADO_CONFIRMANDO_CANCELAMENTO = 'CONFIRMANDO_CANCELAMENTO';

    #[ORM\Id]
    #[ORM\Column]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    private ?int $id = null;

    #[ORM\Column(length: 25, unique: true)]
    private string $telefone = '';

    #[ORM\ManyToOne(targetEntity: Agendamento::class)]
    #[ORM\JoinColumn(name: 'agendamento_id', nullable: true, onDelete: 'SET NULL')]
    private ?AgendamentoInterface $agendamento = null;

    #[ORM\Column(length: 30)]
    private string $estado = self::ESTADO_AGUARDANDO_ACAO;

    /** @var array<string,mixed> */
    #[ORM\Column(name: 'contexto_json', type: Types::JSON)]
    private array $contexto = [];

    #[ORM\Column(name: 'expira_em', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $expiraEm;

    public function __construct()
    {
        $this->expiraEm = new DateTimeImmutable('+30 minutes');
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTelefone(): string
    {
        return $this->telefone;
    }

    public function setTelefone(string $telefone): static
    {
        $this->telefone = $telefone;

        return $this;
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

    public function getEstado(): string
    {
        return $this->estado;
    }

    public function setEstado(string $estado): static
    {
        $this->estado = $estado;

        return $this;
    }

    /** @return array<string,mixed> */
    public function getContexto(): array
    {
        return $this->contexto;
    }

    /** @param array<string,mixed> $contexto */
    public function setContexto(array $contexto): static
    {
        $this->contexto = $contexto;

        return $this;
    }

    public function getExpiraEm(): DateTimeImmutable
    {
        return $this->expiraEm;
    }

    public function setExpiraEm(DateTimeImmutable $expiraEm): static
    {
        $this->expiraEm = $expiraEm;

        return $this;
    }
}
