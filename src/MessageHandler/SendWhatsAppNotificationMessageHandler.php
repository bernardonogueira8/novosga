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

use App\Message\SendWhatsAppNotificationMessage;
use App\Module\DetailedScheduling\Service\WhatsApp\WhatsAppReminderService;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class SendWhatsAppNotificationMessageHandler
{
    public function __construct(
        private WhatsAppReminderService $reminderService,
    ) {
    }

    public function __invoke(SendWhatsAppNotificationMessage $message): void
    {
        $this->reminderService->deliverNotification($message->notificationId);
    }
}
