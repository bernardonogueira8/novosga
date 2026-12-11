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

namespace App\MessageHandler;

use App\Message\AutoResetTicketsMessage;
use App\Service\TicketAutoResetService;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Handles periodic automatic ticket reset checks.
 */
#[AsMessageHandler]
final readonly class AutoResetTicketsMessageHandler
{
    public function __construct(
        private TicketAutoResetService $autoResetService,
    ) {
    }

    public function __invoke(AutoResetTicketsMessage $message): void
    {
        $this->autoResetService->runDueUnits(false);
    }
}
