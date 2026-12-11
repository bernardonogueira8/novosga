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

use App\Entity\Unidade;
use App\Form\Settings\ExtraModulesSettingsFormType;
use App\Repository\UnidadeRepository;
use App\Service\ExtraModulesSettingsService;
use Doctrine\Common\Collections\Collection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * ExtraModulesController
 */
#[Route('/admin/modulos-extras', name: 'admin_extra_modules_')]
class ExtraModulesController extends AbstractController
{
    #[Route('/', name: 'index', methods: ['GET', 'POST'])]
    public function index(
        Request $request,
        ExtraModulesSettingsService $settingsService,
        UnidadeRepository $unidadeRepository,
        TranslatorInterface $translator,
    ): Response {
        $settings = $settingsService->load();
        $selectedUnidades = $settings->detailedSchedulingUnitIds !== []
            ? $unidadeRepository->findBy(['id' => $settings->detailedSchedulingUnitIds])
            : [];

        $form = $this
            ->createForm(ExtraModulesSettingsFormType::class, $settings, [
                'selected_unidades' => $selectedUnidades,
            ])
            ->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            /** @var Collection<int,Unidade>|Unidade[] $units */
            $units = $form->get('detailedSchedulingUnits')->getData() ?? [];
            $unitIds = [];
            foreach ($units as $unit) {
                if ($unit->getId() !== null) {
                    $unitIds[] = $unit->getId();
                }
            }
            $settings->detailedSchedulingUnitIds = $unitIds;

            $clearToken = (bool) $form->get('clearCpfLookupAuthToken')->getData();
            $newToken = trim((string) ($form->get('cpfLookupAuthTokenInput')->getData() ?? ''));
            if ($clearToken) {
                $settings->cpfLookupAuthToken = '';
            } elseif ($newToken !== '') {
                $settings->cpfLookupAuthToken = $newToken;
            }

            $settingsService->save($settings);

            $this->addFlash('success', $translator->trans('admin.extra_modules.saved_success'));

            return $this->redirectToRoute('admin_extra_modules_index');
        }

        return $this->render('admin/modulos_extras/index.html.twig', [
            'tab' => 'modulos_extras',
            'form' => $form,
            'hasCpfToken' => $settings->cpfLookupAuthToken !== '',
        ]);
    }
}
