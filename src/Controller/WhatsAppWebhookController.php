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

namespace App\Controller;

use App\Module\DetailedScheduling\Service\WhatsApp\WhatsAppBotService;
use App\Service\WhatsAppSettingsService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Public webhook receiver for OpenWA incoming WhatsApp messages.
 * Protected by optional X-Webhook-Secret configured in WhatsApp Settings.
 */
#[Route('/webhooks/whatsapp', name: 'cimeb_whatsapp_webhook_')]
class WhatsAppWebhookController extends AbstractController
{
    public function __construct(
        private readonly WhatsAppSettingsService $settingsService,
        private readonly WhatsAppBotService $botService,
    ) {
    }

    #[Route('/openwa', name: 'openwa', methods: ['POST'])]
    public function openwa(Request $request): JsonResponse
    {
        $settings = $this->settingsService->load();
        if ($settings->webhookSecret !== '') {
            $provided = (string) $request->headers->get('X-Webhook-Secret', '');
            if (!hash_equals($settings->webhookSecret, $provided)) {
                return $this->json(['error' => 'Invalid webhook secret.'], Response::HTTP_UNAUTHORIZED);
            }
        }

        /** @var array<string,mixed> $payload */
        $payload = json_decode((string) $request->getContent(), true) ?? [];

        // Supports both OpenWA event envelope (`data.from`, `data.body`) and flat JSON (`from`, `body`)
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : $payload;
        $rawFrom = (string) ($data['from'] ?? $data['phone'] ?? '');
        $body = (string) ($data['body'] ?? $data['text'] ?? '');

        // Ignore group messages (@g.us) or own outbound echoes
        if ($rawFrom === '' || str_ends_with($rawFrom, '@g.us') || ($data['fromMe'] ?? false) === true) {
            return $this->json(['ignored' => true]);
        }

        $phone = preg_replace('/@.*$/', '', $rawFrom) ?? $rawFrom;
        $result = $this->botService->handleIncoming($phone, $body, true);

        return $this->json($result);
    }
}
