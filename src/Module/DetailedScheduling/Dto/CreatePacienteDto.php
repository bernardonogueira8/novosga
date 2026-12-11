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

use App\Validator\Cpf;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * CreatePacienteDto
 */
final readonly class CreatePacienteDto
{
    public function __construct(
        #[Assert\NotBlank]
        #[Cpf]
        public string $cpf = '',
        #[Assert\NotBlank]
        #[Assert\Length(min: 3, max: 150)]
        public string $nome = '',
        #[Assert\NotBlank]
        #[Assert\Date]
        public string $dataNascimento = '',
        #[Assert\NotBlank]
        #[Assert\Length(min: 10, max: 25)]
        public string $telefone = '',
    ) {
    }
}
