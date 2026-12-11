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

namespace App\Module\DetailedScheduling\Service;

use App\Entity\Cliente;
use App\Module\DetailedScheduling\Dto\CreatePacienteDto;
use App\Repository\ClienteRepository;
use App\Repository\PrioridadeRepository;
use App\Service\CpfNormalizer;
use App\Service\PhoneNormalizer;
use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Novosga\Entity\ClienteInterface;
use Novosga\Entity\PrioridadeInterface;
use Psr\Clock\ClockInterface;

/**
 * Hospital-oriented patient service built on top of NovoSGA Cliente entity.
 */
class PacienteService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ClienteRepository $clienteRepository,
        private readonly PrioridadeRepository $prioridadeRepository,
        private readonly CpfNormalizer $cpfNormalizer,
        private readonly PhoneNormalizer $phoneNormalizer,
        private readonly PacienteLookupProviderInterface $lookupProvider,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    public function search(string $term, int $limit = 10): array
    {
        $clientes = $this->clienteRepository->searchPacientes($term, $limit);
        $prioridades = $this->prioridadeRepository->findAtivas();

        return array_map(
            fn (ClienteInterface $cliente): array => $this->serializePaciente($cliente, $prioridades),
            $clientes,
        );
    }

    /**
     * Looks up a patient by CPF locally first, then falls back to the external provider if configured.
     *
     * @return array<string,mixed>
     */
    public function lookupByCpf(string $cpf): array
    {
        $digits = $this->cpfNormalizer->digitsOnly($cpf);
        if (!$this->cpfNormalizer->isValid($digits)) {
            throw new InvalidArgumentException('error.invalid_cpf');
        }

        $prioridades = $this->prioridadeRepository->findAtivas();
        $local = $this->clienteRepository->findOneByCpf($digits);
        if ($local !== null) {
            return [
                'found' => true,
                'source' => 'local',
                'paciente' => $this->serializePaciente($local, $prioridades),
            ];
        }

        if ($this->lookupProvider->isConfigured()) {
            $external = $this->lookupProvider->findByCpf($digits);
            if ($external !== null) {
                $birthDate = $this->parseBirthDate($external->dataNascimento);
                $suggested = $this->suggestPriority($birthDate, $prioridades);

                return [
                    'found' => true,
                    'source' => $external->source,
                    'paciente' => [
                        'id' => null,
                        'cpf' => $external->cpf,
                        'cpfFormatado' => $this->cpfNormalizer->format($external->cpf),
                        'nome' => $external->nome,
                        'dataNascimento' => $birthDate?->format('Y-m-d'),
                        'idade' => $this->calculateAge($birthDate),
                        'telefone' => $external->telefone ?? '',
                        'telefoneFormatado' => $this->phoneNormalizer->format($external->telefone),
                        'suggestedPriorityId' => $suggested?->getId(),
                        'suggestedPriorityName' => $suggested?->getNome(),
                    ],
                ];
            }
        }

        return [
            'found' => false,
            'source' => 'none',
            'cpf' => $digits,
            'cpfFormatado' => $this->cpfNormalizer->format($digits),
            'externalLookupConfigured' => $this->lookupProvider->isConfigured(),
        ];
    }

    public function findExistingByCpf(string $cpf): ?ClienteInterface
    {
        $digits = $this->cpfNormalizer->digitsOnly($cpf);
        if ($digits === '') {
            return null;
        }

        return $this->clienteRepository->findOneByCpf($digits);
    }

    public function create(CreatePacienteDto $dto): ClienteInterface
    {
        $cpfDigits = $this->cpfNormalizer->digitsOnly($dto->cpf);
        if (!$this->cpfNormalizer->isValid($cpfDigits)) {
            throw new InvalidArgumentException('error.invalid_cpf');
        }

        $phoneNormalized = $this->phoneNormalizer->normalize($dto->telefone);
        if (!$this->phoneNormalizer->isValid($phoneNormalized)) {
            throw new InvalidArgumentException('error.invalid_phone');
        }

        $birthDate = $this->parseBirthDate($dto->dataNascimento);
        if ($birthDate === null) {
            throw new InvalidArgumentException('error.invalid_birth_date');
        }

        $now = $this->clock->now();
        if ($birthDate > $now || $this->calculateAge($birthDate) > 130) {
            throw new InvalidArgumentException('error.invalid_birth_date');
        }

        $cliente = (new Cliente())
            ->setDocumento($cpfDigits)
            ->setNome(trim($dto->nome))
            ->setDataNascimento(DateTime::createFromImmutable($birthDate))
            ->setTelefone($phoneNormalized);

        $this->em->persist($cliente);
        $this->em->flush();

        return $cliente;
    }

    /**
     * @param PrioridadeInterface[]|null $prioridades
     * @return array<string,mixed>
     */
    public function serializePaciente(ClienteInterface $cliente, ?array $prioridades = null): array
    {
        $prioridades ??= $this->prioridadeRepository->findAtivas();
        $birthDate = $cliente->getDataNascimento();
        $suggested = $this->suggestPriority($birthDate, $prioridades);
        $documento = (string) ($cliente->getDocumento() ?? '');

        return [
            'id' => $cliente->getId(),
            'nome' => $cliente->getNome(),
            'cpf' => $this->cpfNormalizer->digitsOnly($documento),
            'cpfFormatado' => $this->cpfNormalizer->format($documento),
            'dataNascimento' => $birthDate?->format('Y-m-d'),
            'idade' => $this->calculateAge($birthDate),
            'telefone' => $cliente->getTelefone() ?? '',
            'telefoneFormatado' => $this->phoneNormalizer->format($cliente->getTelefone()),
            'suggestedPriorityId' => $suggested?->getId(),
            'suggestedPriorityName' => $suggested?->getNome(),
        ];
    }

    public function calculateAge(?DateTimeInterface $birthDate): ?int
    {
        if ($birthDate === null) {
            return null;
        }

        $now = $this->clock->now();
        if ($birthDate > $now) {
            return null;
        }

        return $now->diff($birthDate)->y;
    }

    /**
     * Suggests an active priority based on Brazilian statutory age brackets (80+ superpriority, 60+ elderly).
     *
     * @param PrioridadeInterface[] $prioridades
     */
    public function suggestPriority(?DateTimeInterface $birthDate, array $prioridades): ?PrioridadeInterface
    {
        if ($prioridades === []) {
            return null;
        }

        $age = $this->calculateAge($birthDate);
        $normal = null;
        $priorityList = [];

        foreach ($prioridades as $p) {
            if ($p->getPeso() === 0 && $normal === null) {
                $normal = $p;
            } elseif ($p->getPeso() > 0) {
                $priorityList[] = $p;
            }
        }

        if ($age === null || $age < 60 || $priorityList === []) {
            return $normal ?? $prioridades[0];
        }

        usort(
            $priorityList,
            static fn (PrioridadeInterface $a, PrioridadeInterface $b): int => $b->getPeso() <=> $a->getPeso(),
        );

        if ($age >= 80) {
            foreach ($priorityList as $p) {
                if (str_contains(mb_strtolower($p->getNome()), '80')) {
                    return $p;
                }
            }

            return $priorityList[0];
        }

        foreach ($priorityList as $p) {
            $name = mb_strtolower($p->getNome());
            if (str_contains($name, '60') || str_contains($name, 'idoso')) {
                return $p;
            }
        }

        // Fallback to lowest positive-weight priority for 60–79 if no named 60+ priority exists
        return $priorityList[count($priorityList) - 1];
    }

    private function parseBirthDate(?string $value): ?DateTimeImmutable
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        $trimmed = trim($value);
        foreach (['!Y-m-d', '!d/m/Y'] as $format) {
            $parsed = DateTimeImmutable::createFromFormat($format, $trimmed);
            if ($parsed !== false && $parsed->format(ltrim($format, '!')) === $trimmed) {
                return $parsed;
            }
        }

        return null;
    }
}
