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

use App\Module\DetailedScheduling\Service\WhatsApp\WhatsAppReminderService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Scans D-3, D-2, and D-1 appointments and dispatches WhatsApp reminders via Messenger/OpenWA.
 */
#[AsCommand(
    name: 'cimeb:agendamento:enviar-lembretes',
    description: 'Enfileira/envia lembretes automáticos D-3, D-2 e D-1 via WhatsApp (OpenWA).',
)]
class SendWhatsAppRemindersCommand extends Command
{
    public function __construct(
        private readonly WhatsAppReminderService $reminderService,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'Ignora status desativado e janela comercial')
            ->addOption(
                'sync',
                null,
                InputOption::VALUE_NONE,
                'Entrega sincronamente em vez de enfileirar no Messenger',
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $stats = $this->reminderService->dispatchDueReminders(
            (bool) $input->getOption('force'),
            (bool) $input->getOption('sync'),
        );

        $io->success(sprintf(
            'Lembretes processados: %d enfileirado(s), %d já enviado(s), %d fora da janela, %d sem telefone válido.',
            $stats['queued'],
            $stats['skippedExisting'],
            $stats['skippedWindow'],
            $stats['skippedNoPhone'],
        ));

        return self::SUCCESS;
    }
}
