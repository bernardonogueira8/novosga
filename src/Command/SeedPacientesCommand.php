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

namespace App\Command;

use App\Entity\Cliente;
use App\Repository\ClienteRepository;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Populates the `clientes` table with realistic Brazilian patients (valid CPFs, DOBs, WhatsApp phones)
 * for development and QA testing.
 */
#[AsCommand(
    name: 'cimeb:seed:pacientes',
    description: 'Popula a base de pacientes (clientes) com CPFs válidos, datas de nascimento e telefones WhatsApp.',
)]
class SeedPacientesCommand extends Command
{
    private const FIRST_NAMES = [
        'Maria', 'Ana', 'Francisca', 'Antônia', 'Adriana', 'Juliana', 'Márcia', 'Fernanda',
        'Patrícia', 'Aline', 'Sandra', 'Camila', 'Amanda', 'Bruna', 'Jéssica', 'Letícia',
        'José', 'João', 'Antônio', 'Francisco', 'Carlos', 'Paulo', 'Pedro', 'Lucas',
        'Luiz', 'Marcos', 'Luís', 'Gabriel', 'Rafael', 'Daniel', 'Marcelo', 'Bruno',
        'Eduardo', 'Felipe', 'Raimundo', 'Rodrigo', 'Manoel', 'Mateus', 'André', 'Roberto',
        'Helena', 'Beatriz', 'Mariana', 'Cláudia', 'Luciana', 'Simone', 'Sônia', 'Rita',
    ];

    private const MIDDLE_NAMES = [
        'Aparecida', 'Clara', 'Beatriz', 'Eduarda', 'Cristina', 'Lúcia', 'Regina', 'Helena',
        'Carlos', 'Henrique', 'Eduardo', 'Augusto', 'César', 'Roberto', 'Antônio', 'Luiz',
        '', '', '', '', '', '', '', '',
    ];

    private const LAST_NAMES = [
        'Silva', 'Santos', 'Oliveira', 'Souza', 'Rodrigues', 'Ferreira', 'Alves', 'Pereira',
        'Lima', 'Gomes', 'Costa', 'Ribeiro', 'Martins', 'Carvalho', 'Almeida', 'Lopes',
        'Soares', 'Fernandes', 'Vieira', 'Barbosa', 'Rocha', 'Dias', 'Nascimento', 'Andrade',
        'Moreira', 'Nunes', 'Marques', 'Machado', 'Mendes', 'Freitas', 'Cardoso', 'Ramos',
    ];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ClienteRepository $clienteRepository,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('quantidade', 'c', InputOption::VALUE_REQUIRED, 'Quantidade de pacientes a inserir', '50')
            ->addOption(
                'ddd',
                null,
                InputOption::VALUE_REQUIRED,
                'DDD padrão dos telefones WhatsApp (2 dígitos)',
                '71',
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $count = max(1, min(5000, (int) $input->getOption('quantidade')));
        $dddRaw = preg_replace('/\D+/', '', (string) $input->getOption('ddd')) ?? '71';
        $ddd = strlen($dddRaw) === 2 ? $dddRaw : '71';

        $created = 0;
        $sampleRows = [];
        $usedCpfs = [];

        for ($i = 0; $i < $count; $i++) {
            $cpf = $this->generateUniqueValidCpf($usedCpfs);
            $usedCpfs[$cpf] = true;

            $nome = $this->generateFullName();
            $dob = $this->generateBirthDate($i);
            $phone = sprintf('55%s9%08d', $ddd, random_int(10000000, 99999999));

            $cliente = (new Cliente())
                ->setDocumento($cpf)
                ->setNome($nome)
                ->setDataNascimento($dob)
                ->setTelefone($phone);

            $this->em->persist($cliente);
            $created++;

            if (count($sampleRows) < 10) {
                $sampleRows[] = [
                    $nome,
                    $this->formatCpf($cpf),
                    $dob->format('d/m/Y'),
                    sprintf('(%s) %s-%s', $ddd, substr($phone, 4, 5), substr($phone, 9, 4)),
                ];
            }

            if ($created % 100 === 0) {
                $this->em->flush();
                $this->em->clear();
            }
        }

        $this->em->flush();

        $io->success(sprintf('%d paciente(s) inserido(s) com sucesso na base!', $created));
        $io->section('Amostra dos pacientes gerados (primeiros 10)');
        $io->table(['Nome', 'CPF', 'Nascimento', 'Telefone'], $sampleRows);

        return self::SUCCESS;
    }

    /** @param array<string,bool> $used */
    private function generateUniqueValidCpf(array $used): string
    {
        for ($attempt = 0; $attempt < 50; $attempt++) {
            $cpf = $this->generateValidCpf();
            if (isset($used[$cpf])) {
                continue;
            }
            if ($this->clienteRepository->findOneByCpf($cpf) === null) {
                return $cpf;
            }
        }

        return $this->generateValidCpf();
    }

    private function generateValidCpf(): string
    {
        do {
            $digits = [];
            for ($i = 0; $i < 9; $i++) {
                $digits[] = random_int(0, 9);
            }
        } while (count(array_unique($digits)) === 1);

        $sum = 0;
        for ($i = 0; $i < 9; $i++) {
            $sum += $digits[$i] * (10 - $i);
        }
        $rem = $sum % 11;
        $digits[] = $rem < 2 ? 0 : 11 - $rem;

        $sum = 0;
        for ($i = 0; $i < 10; $i++) {
            $sum += $digits[$i] * (11 - $i);
        }
        $rem = $sum % 11;
        $digits[] = $rem < 2 ? 0 : 11 - $rem;

        return implode('', $digits);
    }

    private function generateFullName(): string
    {
        $first = self::FIRST_NAMES[array_rand(self::FIRST_NAMES)];
        $middle = self::MIDDLE_NAMES[array_rand(self::MIDDLE_NAMES)];
        $last1 = self::LAST_NAMES[array_rand(self::LAST_NAMES)];
        $last2 = self::LAST_NAMES[array_rand(self::LAST_NAMES)];
        if ($last2 === $last1) {
            $last2 = '';
        }

        return implode(' ', array_filter([$first, $middle, $last1, $last2], static fn (string $p): bool => $p !== ''));
    }

    private function generateBirthDate(int $index): DateTime
    {
        // Mix realistic hospital age brackets: ~20% 80+, ~25% 60-79, ~55% 18-59
        $mod = $index % 20;
        if ($mod < 4) {
            $age = random_int(80, 94);
        } elseif ($mod < 9) {
            $age = random_int(60, 79);
        } else {
            $age = random_int(18, 59);
        }

        $year = ((int) date('Y')) - $age;
        $month = random_int(1, 12);
        $day = random_int(1, 28);

        return new DateTime(sprintf('%04d-%02d-%02d', $year, $month, $day));
    }

    private function formatCpf(string $cpf): string
    {
        return sprintf(
            '%s.%s.%s-%s',
            substr($cpf, 0, 3),
            substr($cpf, 3, 3),
            substr($cpf, 6, 3),
            substr($cpf, 9, 2),
        );
    }
}
