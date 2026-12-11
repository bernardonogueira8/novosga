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
 * Triggered periodically by Symfony Scheduler to scan and queue D-3/D-2/D-1 WhatsApp reminders.
 */
final readonly class DispatchWhatsAppRemindersMessage
{
}
