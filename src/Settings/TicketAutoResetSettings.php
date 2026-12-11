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

namespace App\Settings;

/**
 * Global automatic daily ticket reset settings (Admin -> Dados).
 */
final class TicketAutoResetSettings
{
    public bool $enabled = false;

    /** Daily local time (HH:MM) interpreted in each unit's timezone. */
    public string $time = '00:00';

    /** Maximum age (in hours) for pending tickets to be preserved across midnight/reset. */
    public int $pendingMaxAgeHours = 8;
}
