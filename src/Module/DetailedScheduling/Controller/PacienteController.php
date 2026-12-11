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

use App\Module\DetailedScheduling\Dto\CreatePacienteDto;
use App\Module\DetailedScheduling\Service\PacienteService;
use InvalidArgumentException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * PacienteController
 */
#[Route('/pacientes', name: 'cimeb_scheduling_pacientes_')]
class PacienteController extends AbstractController
{
    public function __construct(
        private readonly PacienteService $pacienteService,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route('/search', name: 'search', methods: ['GET'])]
    public function search(Request $request): JsonResponse
    {
        $query = (string) $request->query->get('q', '');
        $limit = (int) $request->query->get('limit', 10);

        return $this->json([
            'pacientes' => $this->pacienteService->search($query, $limit),
        ]);
    }

    #[Route('/lookup-cpf/{cpf}', name: 'lookup_cpf', methods: ['GET'])]
    public function lookupByCpf(string $cpf): JsonResponse
    {
        try {
            return $this->json($this->pacienteService->lookupByCpf($cpf));
        } catch (InvalidArgumentException $e) {
            return $this->json([
                'error' => $this->translator->trans($e->getMessage()),
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    #[Route('', name: 'create', methods: ['POST'])]
    public function create(#[MapRequestPayload] CreatePacienteDto $dto): JsonResponse
    {
        $existing = $this->pacienteService->findExistingByCpf($dto->cpf);
        if ($existing !== null) {
            return $this->json([
                'error' => $this->translator->trans('error.paciente_cpf_exists'),
                'paciente' => $this->pacienteService->serializePaciente($existing),
            ], Response::HTTP_CONFLICT);
        }

        try {
            $paciente = $this->pacienteService->create($dto);

            return $this->json([
                'paciente' => $this->pacienteService->serializePaciente($paciente),
            ], Response::HTTP_CREATED);
        } catch (InvalidArgumentException $e) {
            return $this->json([
                'error' => $this->translator->trans($e->getMessage()),
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }
}
