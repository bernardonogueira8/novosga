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
use App\Repository\AgendaTurnoRepository;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Novosga\Entity\LocalInterface;
use Novosga\Entity\ServicoInterface;
use Novosga\Entity\UnidadeInterface;

/**
 * Recurring shift (turno) of a service in a unity, used to generate the hourly grid.
 */
#[ORM\Entity(repositoryClass: AgendaTurnoRepository::class)]
#[ORM\EntityListeners([TimestampableEntityListener::class])]
#[ORM\Table(name: 'agenda_turnos')]
class AgendaTurno implements TimestampableEntityInterface, SoftDeletableEntityInterface
{
    use TimestampableEntityTrait;
    use SoftDeletableEntityTrait;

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

    #[ORM\ManyToOne(targetEntity: Local::class)]
    private ?LocalInterface $local = null;

    #[ORM\Column(length: 60)]
    private string $nome = '';

    /** @var int[] ISO weekdays, 1 (Monday) to 7 (Sunday) */
    #[ORM\Column(type: Types::JSON)]
    private array $diasSemana = [];

    #[ORM\Column(type: Types::TIME_MUTABLE)]
    private ?DateTimeInterface $horaInicio = null;

    #[ORM\Column(type: Types::TIME_MUTABLE)]
    private ?DateTimeInterface $horaFim = null;

    #[ORM\Column]
    private int $totalVagas = 0;

    #[ORM\Column]
    private bool $ativo = true;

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

    public function getLocal(): ?LocalInterface
    {
        return $this->local;
    }

    public function setLocal(?LocalInterface $local): static
    {
        $this->local = $local;

        return $this;
    }

    public function getNome(): string
    {
        return $this->nome;
    }

    public function setNome(string $nome): static
    {
        $this->nome = $nome;

        return $this;
    }

    /** @return int[] */
    public function getDiasSemana(): array
    {
        return array_map('intval', $this->diasSemana);
    }

    /** @param int[] $diasSemana */
    public function setDiasSemana(array $diasSemana): static
    {
        $days = array_values(array_unique(array_map('intval', $diasSemana)));
        sort($days);
        $this->diasSemana = $days;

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

    public function getHoraInicioInt(): int
    {
        return (int) $this->horaInicio?->format('G');
    }

    public function getHoraFimInt(): int
    {
        return (int) $this->horaFim?->format('G');
    }

    public function getTotalVagas(): int
    {
        return $this->totalVagas;
    }

    public function setTotalVagas(int $totalVagas): static
    {
        $this->totalVagas = $totalVagas;

        return $this;
    }

    public function isAtivo(): bool
    {
        return $this->ativo;
    }

    public function setAtivo(bool $ativo): static
    {
        $this->ativo = $ativo;

        return $this;
    }
}
