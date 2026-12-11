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

namespace App\Module\DetailedScheduling\Dto;

/**
 * Immutable DTO representing patient data fetched from an external CPF lookup API.
 */
final readonly class PacienteLookupResult
{
    /**
     * @param array<string,mixed> $extras
     */
    public function __construct(
        public string $cpf,
        public string $nome,
        public ?string $dataNascimento = null,
        public ?string $telefone = null,
        public ?string $email = null,
        public ?string $genero = null,
        public array $extras = [],
        public string $source = 'external_api',
    ) {
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'cpf' => $this->cpf,
            'nome' => $this->nome,
            'dataNascimento' => $this->dataNascimento,
            'telefone' => $this->telefone,
            'email' => $this->email,
            'genero' => $this->genero,
            'extras' => $this->extras,
            'source' => $this->source,
        ];
    }
}
