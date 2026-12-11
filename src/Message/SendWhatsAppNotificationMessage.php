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

namespace App\Message;

/**
 * Queued on Messenger `async` transport to deliver a WhatsApp notification with automatic retries.
 */
final readonly class SendWhatsAppNotificationMessage
{
    public function __construct(
        public int $notificationId,
    ) {
    }
}
