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
use App\Repository\AgendaWhatsAppNotificacaoRepository;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Novosga\Entity\AgendamentoInterface;

/**
 * Idempotent log of WhatsApp reminders and confirmations per Agendamento.
 */
#[ORM\Entity(repositoryClass: AgendaWhatsAppNotificacaoRepository::class)]
#[ORM\EntityListeners([TimestampableEntityListener::class])]
#[ORM\Table(name: 'agenda_whatsapp_notificacoes')]
class AgendaWhatsAppNotificacao implements TimestampableEntityInterface
{
    use TimestampableEntityTrait;

    public const TIPO_D3 = 'LEMBRETE_D3';
    public const TIPO_D2 = 'LEMBRETE_D2';
    public const TIPO_D1 = 'LEMBRETE_D1';
    public const TIPO_CONFIRMACAO = 'CONFIRMACAO';
    public const TIPO_REAGENDAMENTO = 'REAGENDAMENTO';
    public const TIPO_CANCELAMENTO = 'CANCELAMENTO';

    public const STATUS_ENFILEIRADO = 'ENFILEIRADO';
    public const STATUS_ENVIADO = 'ENVIADO';
    public const STATUS_FALHA = 'FALHA';
    public const STATUS_RESPONDIDO = 'RESPONDIDO';

    #[ORM\Id]
    #[ORM\Column]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Agendamento::class)]
    #[ORM\JoinColumn(name: 'agendamento_id', nullable: false, onDelete: 'CASCADE')]
    private ?AgendamentoInterface $agendamento = null;

    #[ORM\Column(length: 30)]
    private string $tipo = self::TIPO_D3;

    #[ORM\Column(length: 25)]
    private string $telefone = '';

    #[ORM\Column(type: Types::TEXT)]
    private string $mensagem = '';

    #[ORM\Column(length: 20)]
    private string $status = self::STATUS_ENFILEIRADO;

    #[ORM\Column(type: Types::SMALLINT)]
    private int $tentativas = 0;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $erro = null;

    #[ORM\Column(name: 'enviado_em', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeImmutable $enviadoEm = null;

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

    public function getTipo(): string
    {
        return $this->tipo;
    }

    public function setTipo(string $tipo): static
    {
        $this->tipo = $tipo;

        return $this;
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

    public function getMensagem(): string
    {
        return $this->mensagem;
    }

    public function setMensagem(string $mensagem): static
    {
        $this->mensagem = $mensagem;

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

    public function getTentativas(): int
    {
        return $this->tentativas;
    }

    public function incrementTentativas(): static
    {
        $this->tentativas++;

        return $this;
    }

    public function getErro(): ?string
    {
        return $this->erro;
    }

    public function setErro(?string $erro): static
    {
        $this->erro = $erro;

        return $this;
    }

    public function getEnviadoEm(): ?DateTimeImmutable
    {
        return $this->enviadoEm;
    }

    public function setEnviadoEm(?DateTimeImmutable $enviadoEm): static
    {
        $this->enviadoEm = $enviadoEm;

        return $this;
    }
}
