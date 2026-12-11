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

use App\Service\WhatsAppSettingsService;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Throwable;

/**
 * OpenWA (@open-wa/wa-automate Easy API) adapter with built-in dry-run mode.
 */
final readonly class OpenWaGateway implements WhatsAppGatewayInterface
{
    public function __construct(
        private HttpClientInterface $httpClient,
        private WhatsAppSettingsService $settingsService,
        private LoggerInterface $logger,
    ) {
    }

    public function sendText(string $phoneDigits, string $message): void
    {
        $settings = $this->settingsService->load();

        if ($settings->dryRun) {
            $this->logger->info('[WhatsApp dryRun] Simulated sendText', [
                'to' => $phoneDigits,
                'preview' => mb_substr($message, 0, 120),
            ]);

            return;
        }

        if ($settings->openwaUrl === '') {
            throw new RuntimeException('URL da instância OpenWA não configurada.');
        }

        $headers = ['Content-Type' => 'application/json'];
        if ($settings->openwaApiKey !== '') {
            $headers['api_key'] = $settings->openwaApiKey;
        }

        try {
            $response = $this->httpClient->request('POST', $settings->openwaUrl . '/sendText', [
                'headers' => $headers,
                'json' => [
                    'args' => [
                        'to' => $phoneDigits . '@c.us',
                        'content' => $message,
                    ],
                ],
                'timeout' => 10,
            ]);

            $status = $response->getStatusCode();
            if ($status < 200 || $status >= 300) {
                throw new RuntimeException(sprintf('OpenWA respondeu HTTP %d.', $status));
            }
        } catch (Throwable $e) {
            throw new RuntimeException('Falha ao enviar mensagem via OpenWA: ' . $e->getMessage(), 0, $e);
        }
    }
}
