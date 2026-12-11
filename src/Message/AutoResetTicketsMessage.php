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
 * Triggered every minute by Symfony Scheduler to run due automatic ticket resets.
 */
final readonly class AutoResetTicketsMessage
{
}
