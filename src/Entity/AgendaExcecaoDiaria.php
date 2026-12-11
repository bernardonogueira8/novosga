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
use App\Repository\AgendaExcecaoDiariaRepository;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Novosga\Entity\ServicoInterface;
use Novosga\Entity\UnidadeInterface;

/**
 * Per-day vacancy override for a specific shift ("Ajustar vagas deste dia").
 */
#[ORM\Entity(repositoryClass: AgendaExcecaoDiariaRepository::class)]
#[ORM\EntityListeners([TimestampableEntityListener::class])]
#[ORM\Table(name: 'agenda_excecoes_diarias')]
class AgendaExcecaoDiaria implements TimestampableEntityInterface
{
    use TimestampableEntityTrait;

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

    #[ORM\ManyToOne(targetEntity: AgendaTurno::class)]
    #[ORM\JoinColumn(nullable: false)]
    private ?AgendaTurno $turno = null;

    #[ORM\ManyToOne(targetEntity: Usuario::class)]
    private ?Usuario $usuario = null;

    #[ORM\Column(type: Types::DATE_MUTABLE)]
    private ?DateTimeInterface $data = null;

    #[ORM\Column]
    private int $totalVagasAjustado = 0;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $motivo = null;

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

    public function getUsuario(): ?Usuario
    {
        return $this->usuario;
    }

    public function setUsuario(?Usuario $usuario): static
    {
        $this->usuario = $usuario;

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

    public function getTotalVagasAjustado(): int
    {
        return $this->totalVagasAjustado;
    }

    public function setTotalVagasAjustado(int $totalVagasAjustado): static
    {
        $this->totalVagasAjustado = $totalVagasAjustado;

        return $this;
    }

    public function getMotivo(): ?string
    {
        return $this->motivo;
    }

    public function setMotivo(?string $motivo): static
    {
        $this->motivo = $motivo;

        return $this;
    }
}
