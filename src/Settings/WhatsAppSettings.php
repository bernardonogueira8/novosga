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
 * Configuration for the WhatsApp (OpenWA) self-service scheduling agent.
 */
final class WhatsAppSettings
{
    public bool $enabled = false;

    /** Base URL of the OpenWA Easy API service, e.g. http://openwa:8002 */
    public string $openwaUrl = '';

    /** Optional API key header sent to OpenWA */
    public string $openwaApiKey = '';

    /** Optional shared secret validated on incoming webhook requests (X-Webhook-Secret) */
    public string $webhookSecret = '';

    /** Commercial sending window (HH:MM in each unit's timezone) */
    public string $sendWindowStart = '08:00';
    public string $sendWindowEnd = '18:00';

    /** Maximum reschedules allowed per appointment via WhatsApp */
    public int $maxReschedules = 2;

    /** Minimum hours before appointment required to allow self-service reschedule */
    public int $minHoursBeforeReschedule = 12;

    /** Whether patients can cancel appointments via WhatsApp (option 3) */
    public bool $allowCancel = true;

    /** When true, marks messages as ENVIADO locally without making HTTP calls to OpenWA */
    public bool $dryRun = true;
}
