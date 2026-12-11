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
use App\Module\DetailedScheduling\Service\PacienteLookupProviderInterface;
use App\Repository\PrioridadeRepository;
use App\Service\ExtraModulesSettingsService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * DefaultController for CIMEB Detailed Scheduling module.
 */
class DefaultController extends AbstractController
{
    #[Route('/', name: 'cimeb_scheduling_index', methods: ['GET'])]
    public function index(): RedirectResponse
    {
        return $this->redirectToRoute('cimeb_scheduling_calendario_index');
    }

    #[Route('/pacientes/gerenciar', name: 'cimeb_scheduling_pacientes_page', methods: ['GET'])]
    public function pacientes(
        PrioridadeRepository $prioridadeRepository,
        ExtraModulesSettingsService $extraModulesSettings,
        PacienteLookupProviderInterface $lookupProvider,
    ): Response {
        /** @var Usuario|null $usuario */
        $usuario = $this->getUser();
        $unidade = $usuario?->getLotacao()?->getUnidade();

        return $this->render('cimeb_scheduling/index.html.twig', [
            'activeNav' => 'pacientes',
            'unidade' => $unidade,
            'prioridades' => $prioridadeRepository->findAtivas(),
            'settings' => $extraModulesSettings->load(),
            'cpfLookupConfigured' => $lookupProvider->isConfigured(),
        ]);
    }
}
