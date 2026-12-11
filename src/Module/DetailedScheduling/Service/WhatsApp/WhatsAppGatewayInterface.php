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

namespace App\Module\DetailedScheduling\Service\WhatsApp;

use RuntimeException;

/**
 * Provider-agnostic WhatsApp gateway contract (allows swapping OpenWA for Evolution/Meta Cloud API).
 */
interface WhatsAppGatewayInterface
{
    /**
     * Sends a text message to a normalized E.164 digits phone number (e.g. "5571999998888").
     *
     * @throws RuntimeException on transport or provider error
     */
    public function sendText(string $phoneDigits, string $message): void;
}
