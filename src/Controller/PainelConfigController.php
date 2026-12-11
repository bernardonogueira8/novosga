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

use App\Entity\Usuario;
use App\Service\PainelExtendedSettingsService;
use App\Settings\PainelExtendedSettings;
use Novosga\Entity\PainelInterface;
use Novosga\Service\PainelServiceInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Advanced configuration screen for TV Panels (media/IPTV, audio/TTS, presets & hospital layout).
 * Mounted under /novosga.panel so it inherits the panel module's authentication & RBAC.
 */
#[Route('/novosga.panel', name: 'cimeb_panel_config_')]
class PainelConfigController extends AbstractController
{
    private const CSRF_ID = 'cimeb_panel_config';

    public function __construct(
        private readonly PainelServiceInterface $painelService,
        private readonly PainelExtendedSettingsService $extendedService,
    ) {
    }

    #[Route('/{id}/avancado', name: 'edit', methods: ['GET', 'POST'], requirements: ['id' => '\d+'])]
    public function edit(Request $request, int $id): Response
    {
        $user = $this->getUser();
        $unidade = $user instanceof Usuario ? $user->getLotacao()?->getUnidade() : null;
        if ($unidade === null) {
            throw $this->createAccessDeniedException();
        }

        /** @var PainelInterface|null $painel */
        $painel = $this->painelService->getById($id);
        if ($painel === null || $painel->getUnidade()?->getId() !== $unidade->getId()) {
            throw $this->createNotFoundException();
        }

        $settings = $this->extendedService->load($painel);

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid(self::CSRF_ID, (string) $request->request->get('_token'))) {
                $this->addFlash('error', 'Token de segurança inválido. Tente novamente.');

                return $this->redirectToRoute('cimeb_panel_config_edit', ['id' => $id]);
            }

            $this->hydrateFromRequest($settings, $request);
            $this->extendedService->save($painel, $settings);
            $this->addFlash('success', 'Configurações avançadas do painel salvas com sucesso!');

            return $this->redirectToRoute('cimeb_panel_config_edit', ['id' => $id]);
        }

        return $this->render('painel/config.html.twig', [
            'painel' => $painel,
            'settings' => $settings,
            'alerts' => PainelExtendedSettingsService::ALERTS,
            'presets' => $this->extendedService->colorPresets(),
        ]);
    }

    private function hydrateFromRequest(PainelExtendedSettings $s, Request $request): void
    {
        $post = $request->request;

        $s->locale = trim((string) $post->get('locale', 'pt_BR'));
        $s->footerText = mb_substr(trim((string) $post->get('footerText', '')), 0, 140);
        $s->showPatientName = $post->getBoolean('showPatientName');

        $colorFields = [
            'pageBgColorNormal', 'pageFontColorNormal',
            'pageBgColorPriority', 'pageFontColorPriority',
            'featuredFontColorNormal', 'featuredFontColorPriority',
            'historyFontColorNormal', 'historyFontColorPriority',
            'sidebarBgColorNormal', 'sidebarFontColorNormal',
            'sidebarBgColorPriority', 'sidebarFontColorPriority',
            'footerBgColorNormal', 'footerFontColorNormal',
            'footerBgColorPriority', 'footerFontColorPriority',
            'clockBgColorNormal', 'clockFontColorNormal',
            'clockBgColorPriority', 'clockFontColorPriority',
        ];
        foreach ($colorFields as $field) {
            $val = trim((string) $post->get($field, ''));
            if (preg_match('/^#[0-9a-fA-F]{3,6}$/', $val) === 1) {
                $s->$field = $val;
            }
        }

        $s->mediaEnabled = $post->getBoolean('mediaEnabled');
        $s->mediaType = trim((string) $post->get('mediaType', PainelExtendedSettings::MEDIA_SLIDES));
        $s->mediaUrl = mb_substr(trim((string) $post->get('mediaUrl', '')), 0, 1000);
        $s->mediaChannelName = mb_substr(trim((string) $post->get('mediaChannelName', '')), 0, 120);
        $s->mediaPlaylistUrl = mb_substr(trim((string) $post->get('mediaPlaylistUrl', '')), 0, 1000);
        $s->mediaSlides = trim((string) $post->get('mediaSlides', ''));
        $s->mediaInterval = (int) $post->get('mediaInterval', '10');
        $s->mediaMuted = $post->getBoolean('mediaMuted');

        $s->alert = trim((string) $post->get('alert', 'ekiga-vm.wav'));
        $s->speech = $post->getBoolean('speech');
    }
}
