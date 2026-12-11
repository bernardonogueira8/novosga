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

use App\Entity\Unidade;
use App\Service\TicketAutoResetService;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Executes the automatic daily ticket reset (preserving recent pending tickets <= Xh).
 */
#[AsCommand(
    name: 'novosga:reset:auto',
    description: 'Executa o reinício automático de senhas para unidades elegíveis (ou forçado com --force).',
)]
class AutoResetCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly TicketAutoResetService $autoResetService,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('unidade', InputArgument::OPTIONAL, 'ID de uma unidade específica')
            ->addOption(
                'force',
                'f',
                InputOption::VALUE_NONE,
                'Força execução mesmo fora do horário ou já executado hoje',
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $unidadeId = (int) $input->getArgument('unidade');
        $force = (bool) $input->getOption('force');
        $unidade = null;

        if ($unidadeId > 0) {
            $unidade = $this->em->find(Unidade::class, $unidadeId);
            if ($unidade === null) {
                throw new InvalidArgumentException(sprintf('Unidade inválida: %d', $unidadeId));
            }
        }

        $results = $this->autoResetService->runDueUnits($force, $unidade);
        if ($results === []) {
            $io->note('Nenhuma unidade elegível para reinício automático neste momento.');

            return self::SUCCESS;
        }

        $rows = [];
        $hasErrors = false;
        foreach ($results as $r) {
            if ($r['status'] !== 'ok') {
                $hasErrors = true;
            }
            $rows[] = [
                $r['unidadeId'],
                $r['unidadeNome'],
                $r['status'],
                $r['archivedCount'],
                $r['expiredPendingCount'],
                $r['preservedPendingCount'],
                $r['error'] ?? '-',
            ];
        }

        $io->table(
            ['ID', 'Unidade', 'Status', 'Arquivados', 'Expirados', 'Preservados', 'Erro'],
            $rows,
        );

        return $hasErrors ? self::FAILURE : self::SUCCESS;
    }
}
