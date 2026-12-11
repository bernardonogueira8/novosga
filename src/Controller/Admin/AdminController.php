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

namespace App\Controller\Admin;

use App\Form\Settings\AppearanceSettingsFormType;
use App\Form\Settings\BehaviorSettingsFormType;
use App\Form\Settings\QueueSettingsFormType;
use App\Repository\UnidadeRepository;
use App\Service\ApplicationSettingsService;
use App\Service\AtendimentoService;
use App\Service\TicketAutoResetService;
use App\Service\TicketAutoResetSettingsService;
use Novosga\Http\Envelope;
use App\Entity\Usuario;
use Novosga\Service\FileUploaderServiceInterface;
use Novosga\Settings\AppearanceSettings;
use Novosga\Settings\BehaviorSettings;
use Novosga\Settings\QueueSettings;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * AdminController
 *
 * @author Rogerio Lino <rogeriolino@gmail.com>
 */
#[Route('/admin', name: 'admin_')]
class AdminController extends AbstractController
{
    #[Route('/', name: 'index')]
    public function index(
        Request $request,
        ApplicationSettingsService $service,
        FileUploaderServiceInterface $fileUploader,
    ): Response {
        $app = $service->loadSettings();
        $appearanceForm = $this->createAppearanceSettingsForm($request, $app->appearance);
        $behaviorForm = $this->createBehaviorSettingsForm($request, $app->behavior);
        $queueForm = $this->createQueueSettingsForm($request, $app->queue);

        if ($appearanceForm->isSubmitted() && $appearanceForm->isValid()) {
            $logoNavbarFile = $appearanceForm->get('logoNavbar')->getData();
            if ($logoNavbarFile instanceof UploadedFile) {
                $app->appearance->logoNavbar = $fileUploader->upload($logoNavbarFile, 'logo-navbar');
            }
            $logoLoginFile = $appearanceForm->get('logoLogin')->getData();
            if ($logoLoginFile instanceof UploadedFile) {
                $app->appearance->logoLogin = $fileUploader->upload($logoLoginFile, 'logo-login');
            }

            $service->saveAppearanceSettings($app->appearance);

            $this->addFlash('success', 'Configuração de aparência salva com sucesso');

            return $this->redirectToRoute('admin_index');
        }

        if ($behaviorForm->isSubmitted() && $behaviorForm->isValid()) {
            $service->saveBehaviorSettings($app->behavior);

            $this->addFlash('success', 'Configuração de comportamento salva com sucesso');

            return $this->redirectToRoute('admin_index');
        }

        if ($queueForm->isSubmitted() && $queueForm->isValid()) {
            $service->saveQueueSettings($app->queue);

            $this->addFlash('success', 'Configuração de ordenação da fila salva com sucesso');

            return $this->redirectToRoute('admin_index');
        }

        return $this->render('admin/index.html.twig', [
            'tab' => 'index',
            'appearanceForm' => $appearanceForm,
            'behaviorForm' => $behaviorForm,
            'queueForm' => $queueForm,
        ]);
    }

    #[Route('/dados', name: 'dados', methods: ['GET'])]
    public function dados(
        TicketAutoResetSettingsService $autoResetSettings,
        UnidadeRepository $unidadeRepository,
        ClockInterface $clock,
    ): Response {
        $settings = $autoResetSettings->load();
        $nowUtc = $clock->now();
        $unidades = $unidadeRepository->findBy(['ativo' => true], ['nome' => 'ASC']);
        $unitStatuses = [];

        foreach ($unidades as $unidade) {
            $lastRun = $autoResetSettings->getLastRun($unidade);
            $nextRun = $autoResetSettings->nextScheduledRun($unidade, $settings, $nowUtc, $lastRun);
            $unitStatuses[] = [
                'unidade' => $unidade,
                'timezone' => $unidade->getDateTimeZone()->getName(),
                'lastRun' => $lastRun,
                'nextRun' => $nextRun,
            ];
        }

        return $this->render('admin/dados/index.html.twig', [
            'tab' => 'dados',
            'autoReset' => $settings,
            'unitStatuses' => $unitStatuses,
        ]);
    }

    #[Route('/dados/auto-reset', name: 'dados_auto_reset_save', methods: ['POST'])]
    public function saveAutoReset(
        Request $request,
        TicketAutoResetSettingsService $autoResetSettings,
    ): Response {
        if (!$this->isCsrfTokenValid('admin_auto_reset', (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Token de segurança inválido.');

            return $this->redirectToRoute('admin_dados');
        }

        $settings = $autoResetSettings->load();
        $settings->enabled = $request->request->getBoolean('enabled');
        $settings->time = (string) $request->request->get('time', '00:00');
        $settings->pendingMaxAgeHours = (int) $request->request->get('pendingMaxAgeHours', '8');
        $autoResetSettings->save($settings);

        $this->addFlash('success', 'Configuração de reinício automático salva com sucesso.');

        return $this->redirectToRoute('admin_dados');
    }

    #[Route('/dados/auto-reset/run', name: 'dados_auto_reset_run', methods: ['POST'])]
    public function runAutoResetNow(
        Request $request,
        TicketAutoResetService $autoResetService,
    ): Response {
        if (!$this->isCsrfTokenValid('admin_auto_reset', (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Token de segurança inválido.');

            return $this->redirectToRoute('admin_dados');
        }

        $results = $autoResetService->runDueUnits(true);
        $ok = count(array_filter($results, static fn (array $r): bool => $r['status'] === 'ok'));
        $err = count($results) - $ok;

        if ($err > 0) {
            $this->addFlash('error', sprintf('Reinício executado: %d unidade(s) OK, %d com erro.', $ok, $err));
        } else {
            $this->addFlash('success', sprintf('Reinício com preservação executado em %d unidade(s).', $ok));
        }

        return $this->redirectToRoute('admin_dados');
    }

    #[Route("/remove-settings-file", name: "remove_settings_file", methods: ['DELETE'])]
    public function removeFile(Request $request, ApplicationSettingsService $service): Response
    {
        $key = $request->request->get('key');
        switch ($key) {
            case 'logoNavbar':
            case 'logoLogin':
                $app = $service->loadSettings();
                if ($key === 'logoNavbar') {
                    $app->appearance->logoNavbar = '';
                } else {
                    $app->appearance->logoLogin = '';
                }
                $service->saveSettings($app);
                break;
        }

        return $this->json([ 'success' => true ]);
    }

    #[Route('/acumular_atendimentos', name: 'acumular_atendimentos', methods: ['POST'])]
    public function acumularAtendimentos(AtendimentoService $service, ClockInterface $clock): Response
    {
        /** @var Usuario */
        $usuario = $this->getUser();

        $envelope = new Envelope();
        $service->acumularAtendimentos($usuario, null, $clock->now());

        return $this->json($envelope);
    }

    #[Route('/limpar_atendimentos', name: 'limpar_atendimentos', methods: ['POST'])]
    public function limparAtendimentos(AtendimentoService $service): Response
    {
        /** @var Usuario */
        $usuario = $this->getUser();

        $envelope = new Envelope();
        $service->limparDados($usuario, null);

        return $this->json($envelope);
    }

    private function createAppearanceSettingsForm(Request $request, AppearanceSettings $settings): FormInterface
    {
        return $this
            ->createForm(AppearanceSettingsFormType::class, $settings)
            ->handleRequest($request);
    }

    private function createBehaviorSettingsForm(Request $request, BehaviorSettings $settings): FormInterface
    {
        return $this
            ->createForm(BehaviorSettingsFormType::class, $settings)
            ->handleRequest($request);
    }

    private function createQueueSettingsForm(Request $request, QueueSettings $settings): FormInterface
    {
        return $this
            ->createForm(QueueSettingsFormType::class, $settings)
            ->handleRequest($request);
    }
}
