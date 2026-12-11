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

namespace App\Module\DetailedScheduling\Controller;

use App\Entity\Usuario;
use App\Module\DetailedScheduling\Service\WhatsApp\WhatsAppBotService;
use App\Module\DetailedScheduling\Service\WhatsApp\WhatsAppReminderService;
use App\Repository\AgendaWhatsAppNotificacaoRepository;
use App\Service\WhatsAppSettingsService;
use Novosga\Entity\UnidadeInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * WhatsApp (OpenWA) configuration, monitoring log, and interactive chat simulator.
 */
#[Route('/whatsapp', name: 'cimeb_scheduling_whatsapp_')]
class WhatsAppController extends AbstractController
{
    private const CSRF_ID = 'cimeb_whatsapp_settings';

    public function __construct(
        private readonly WhatsAppSettingsService $settingsService,
        private readonly WhatsAppReminderService $reminderService,
        private readonly WhatsAppBotService $botService,
        private readonly AgendaWhatsAppNotificacaoRepository $notificacaoRepository,
    ) {
    }

    #[Route('/', name: 'index', methods: ['GET', 'POST'])]
    public function index(Request $request): Response
    {
        $unidade = $this->currentUnidade();
        $settings = $this->settingsService->load();

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid(self::CSRF_ID, (string) $request->request->get('_token'))) {
                $this->addFlash('error', 'Token de segurança inválido.');

                return $this->redirectToRoute('cimeb_scheduling_whatsapp_index');
            }

            $post = $request->request;
            $settings->enabled = $post->getBoolean('enabled');
            $settings->dryRun = $post->getBoolean('dryRun');
            $settings->openwaUrl = (string) $post->get('openwaUrl', '');
            $settings->openwaApiKey = (string) $post->get('openwaApiKey', '');
            $settings->webhookSecret = (string) $post->get('webhookSecret', '');
            $settings->sendWindowStart = (string) $post->get('sendWindowStart', '08:00');
            $settings->sendWindowEnd = (string) $post->get('sendWindowEnd', '18:00');
            $settings->maxReschedules = (int) $post->get('maxReschedules', '2');
            $settings->minHoursBeforeReschedule = (int) $post->get('minHoursBeforeReschedule', '12');
            $settings->allowCancel = $post->getBoolean('allowCancel');

            $this->settingsService->save($settings);
            $this->addFlash('success', 'Configurações do WhatsApp (OpenWA) salvas com sucesso!');

            return $this->redirectToRoute('cimeb_scheduling_whatsapp_index');
        }

        return $this->render('cimeb_scheduling/whatsapp.html.twig', [
            'activeNav' => 'whatsapp',
            'unidade' => $unidade,
            'settings' => $settings,
            'logs' => $this->notificacaoRepository->findRecent(30),
        ]);
    }

    #[Route('/disparar', name: 'dispatch', methods: ['POST'])]
    public function dispatchNow(Request $request): RedirectResponse
    {
        if (!$this->isCsrfTokenValid(self::CSRF_ID, (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Token de segurança inválido.');

            return $this->redirectToRoute('cimeb_scheduling_whatsapp_index');
        }

        $stats = $this->reminderService->dispatchDueReminders(true, true);
        $this->addFlash(
            'success',
            sprintf(
                'Régua D-3/D-2/D-1 executada: %d enviado(s), %d já enviado(s), %d sem telefone válido.',
                $stats['queued'],
                $stats['skippedExisting'],
                $stats['skippedNoPhone'],
            ),
        );

        return $this->redirectToRoute('cimeb_scheduling_whatsapp_index');
    }

    #[Route('/simular', name: 'simulate', methods: ['POST'])]
    public function simulate(Request $request): JsonResponse
    {
        /** @var array<string,mixed> $data */
        $data = json_decode((string) $request->getContent(), true) ?? [];
        $phone = trim((string) ($data['phone'] ?? ''));
        $text = trim((string) ($data['text'] ?? ''));

        if ($phone === '' || $text === '') {
            return $this->json(['error' => 'Informe telefone e mensagem.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->json($this->botService->handleIncoming($phone, $text, false));
    }

    private function currentUnidade(): ?UnidadeInterface
    {
        $user = $this->getUser();

        return $user instanceof Usuario ? $user->getLotacao()?->getUnidade() : null;
    }
}
