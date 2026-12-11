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
use App\Repository\AgendaFechamentoRepository;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Novosga\Entity\ServicoInterface;
use Novosga\Entity\UnidadeInterface;

/**
 * Schedule closure (feriado, inventário, etc). A NULL unidade means "all unities".
 */
#[ORM\Entity(repositoryClass: AgendaFechamentoRepository::class)]
#[ORM\EntityListeners([TimestampableEntityListener::class])]
#[ORM\Table(name: 'agenda_fechamentos')]
class AgendaFechamento implements TimestampableEntityInterface, SoftDeletableEntityInterface
{
    use TimestampableEntityTrait;
    use SoftDeletableEntityTrait;

    public const ABRANGENCIA_DIA_INTEIRO = 'DIA_INTEIRO';
    public const ABRANGENCIA_TURNO = 'TURNO';
    public const ABRANGENCIA_HORARIO = 'HORARIO_PERSONALIZADO';

    public const MOTIVO_FERIADO = 'FERIADO';
    public const MOTIVO_PONTO_FACULTATIVO = 'PONTO_FACULTATIVO';
    public const MOTIVO_INVENTARIO = 'INVENTARIO';
    public const MOTIVO_OUTROS = 'OUTROS';

    public const ORIGEM_MANUAL = 'MANUAL';
    public const ORIGEM_IMPORTACAO = 'IMPORTACAO_FERIADO';

    #[ORM\Id]
    #[ORM\Column]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Unidade::class)]
    private ?UnidadeInterface $unidade = null;

    #[ORM\ManyToOne(targetEntity: Servico::class)]
    private ?ServicoInterface $servico = null;

    #[ORM\ManyToOne(targetEntity: AgendaTurno::class)]
    private ?AgendaTurno $turno = null;

    #[ORM\ManyToOne(targetEntity: Usuario::class)]
    private ?Usuario $usuarioCriacao = null;

    #[ORM\Column(type: Types::DATE_MUTABLE)]
    private ?DateTimeInterface $dataInicio = null;

    #[ORM\Column(type: Types::DATE_MUTABLE)]
    private ?DateTimeInterface $dataFim = null;

    #[ORM\Column(length: 30)]
    private string $abrangencia = self::ABRANGENCIA_DIA_INTEIRO;

    #[ORM\Column(type: Types::TIME_MUTABLE, nullable: true)]
    private ?DateTimeInterface $horaInicio = null;

    #[ORM\Column(type: Types::TIME_MUTABLE, nullable: true)]
    private ?DateTimeInterface $horaFim = null;

    #[ORM\Column(length: 30)]
    private string $motivoTipo = self::MOTIVO_FERIADO;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $motivoOutros = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $observacao = null;

    #[ORM\Column(length: 30)]
    private string $origem = self::ORIGEM_MANUAL;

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

    public function getTurno(): ?AgendaTurno
    {
        return $this->turno;
    }

    public function setTurno(?AgendaTurno $turno): static
    {
        $this->turno = $turno;

        return $this;
    }

    public function getUsuarioCriacao(): ?Usuario
    {
        return $this->usuarioCriacao;
    }

    public function setUsuarioCriacao(?Usuario $usuario): static
    {
        $this->usuarioCriacao = $usuario;

        return $this;
    }

    public function getDataInicio(): ?DateTimeInterface
    {
        return $this->dataInicio;
    }

    public function setDataInicio(?DateTimeInterface $dataInicio): static
    {
        $this->dataInicio = $dataInicio;

        return $this;
    }

    public function getDataFim(): ?DateTimeInterface
    {
        return $this->dataFim;
    }

    public function setDataFim(?DateTimeInterface $dataFim): static
    {
        $this->dataFim = $dataFim;

        return $this;
    }

    public function getAbrangencia(): string
    {
        return $this->abrangencia;
    }

    public function setAbrangencia(string $abrangencia): static
    {
        $this->abrangencia = $abrangencia;

        return $this;
    }

    public function getHoraInicio(): ?DateTimeInterface
    {
        return $this->horaInicio;
    }

    public function setHoraInicio(?DateTimeInterface $horaInicio): static
    {
        $this->horaInicio = $horaInicio;

        return $this;
    }

    public function getHoraFim(): ?DateTimeInterface
    {
        return $this->horaFim;
    }

    public function setHoraFim(?DateTimeInterface $horaFim): static
    {
        $this->horaFim = $horaFim;

        return $this;
    }

    public function getMotivoTipo(): string
    {
        return $this->motivoTipo;
    }

    public function setMotivoTipo(string $motivoTipo): static
    {
        $this->motivoTipo = $motivoTipo;

        return $this;
    }

    public function getMotivoOutros(): ?string
    {
        return $this->motivoOutros;
    }

    public function setMotivoOutros(?string $motivoOutros): static
    {
        $this->motivoOutros = $motivoOutros;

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

    public function getOrigem(): string
    {
        return $this->origem;
    }

    public function setOrigem(string $origem): static
    {
        $this->origem = $origem;

        return $this;
    }

    public function getMotivoLabel(): string
    {
        return match ($this->motivoTipo) {
            self::MOTIVO_FERIADO => 'Feriado',
            self::MOTIVO_PONTO_FACULTATIVO => 'Ponto facultativo',
            self::MOTIVO_INVENTARIO => 'Inventário',
            default => $this->motivoOutros ?: 'Outros',
        };
    }
}
