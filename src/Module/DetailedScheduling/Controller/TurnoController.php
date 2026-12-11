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

use App\Entity\AgendaTurno;
use App\Entity\Local;
use App\Entity\Servico;
use App\Entity\ServicoUnidade;
use App\Entity\Usuario;
use App\Module\DetailedScheduling\Service\AgendaTurnoService;
use App\Module\DetailedScheduling\Service\SlotDistributor;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Novosga\Entity\ServicoInterface;
use Novosga\Entity\UnidadeInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Shift (turno) and vacancies configuration screen.
 */
#[Route('/turnos', name: 'cimeb_scheduling_turnos_')]
class TurnoController extends AbstractController
{
    private const CSRF_ID = 'cimeb_scheduling';
    private const DOMAIN = 'CimebDetailedSchedulingBundle';

    public function __construct(
        private readonly AgendaTurnoService $turnoService,
        private readonly SlotDistributor $distributor,
        private readonly EntityManagerInterface $em,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route('/', name: 'index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $unidade = $this->currentUnidade();
        if ($unidade === null) {
            return $this->redirectToRoute('cimeb_scheduling_index');
        }

        $edit = null;
        $editId = (int) $request->query->get('edit', '0');
        if ($editId > 0) {
            $edit = $this->turnoService->findInUnidade($editId, $unidade);
        }

        return $this->render('cimeb_scheduling/turnos.html.twig', [
            'activeNav' => 'turnos',
            'unidade' => $unidade,
            'turnos' => $this->turnoService->listByUnidade($unidade),
            'edit' => $edit,
            'servicos' => $this->servicosDaUnidade($unidade),
            'locais' => $this->em->getRepository(Local::class)->findBy([], ['nome' => 'ASC']),
            'dias' => [1 => 'Seg', 2 => 'Ter', 3 => 'Qua', 4 => 'Qui', 5 => 'Sex', 6 => 'Sáb', 7 => 'Dom'],
            'previewBlocks' => $edit !== null ? $this->turnoService->slotsFor($edit) : [],
        ]);
    }

    #[Route('/preview', name: 'preview', methods: ['GET'])]
    public function preview(Request $request): JsonResponse
    {
        try {
            $blocks = $this->distributor->distribute(
                (int) $request->query->get('inicio', '0'),
                (int) $request->query->get('fim', '0'),
                (int) $request->query->get('vagas', '0'),
            );

            return $this->json(['blocks' => $blocks]);
        } catch (InvalidArgumentException $e) {
            return $this->json(
                ['error' => $this->translator->trans($e->getMessage(), [], self::DOMAIN)],
                Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }
    }

    #[Route('/', name: 'save', methods: ['POST'])]
    public function save(Request $request): RedirectResponse
    {
        $unidade = $this->currentUnidade();
        if ($unidade === null || !$this->isCsrfTokenValid(self::CSRF_ID, (string) $request->request->get('_token'))) {
            return $this->redirectToRoute('cimeb_scheduling_index');
        }

        $id = (int) $request->request->get('id', '0');
        $turno = $id > 0 ? $this->turnoService->findInUnidade($id, $unidade) : new AgendaTurno();
        if ($turno === null) {
            return $this->redirectToRoute('cimeb_scheduling_turnos_index');
        }

        $servico = $this->findServicoDaUnidade($unidade, (int) $request->request->get('servico', '0'));
        $localId = (int) $request->request->get('local', '0');
        $local = $localId > 0 ? $this->em->getRepository(Local::class)->find($localId) : null;

        $turno
            ->setUnidade($unidade)
            ->setServico($servico)
            ->setLocal($local)
            ->setNome((string) $request->request->get('nome', ''))
            ->setDiasSemana(array_map('intval', $request->request->all('dias')))
            ->setHoraInicio(new DateTime(sprintf('1970-01-01 %02d:00:00', (int) $request->request->get('inicio', '0'))))
            ->setHoraFim(new DateTime(sprintf('1970-01-01 %02d:00:00', (int) $request->request->get('fim', '0'))))
            ->setTotalVagas((int) $request->request->get('vagas', '0'))
            ->setAtivo($request->request->getBoolean('ativo'));

        try {
            $this->turnoService->save($turno);
            $this->addFlash('success', 'Turno salvo com sucesso!');
        } catch (InvalidArgumentException $e) {
            $this->addFlash('error', $this->translator->trans($e->getMessage(), [], self::DOMAIN));

            return $this->redirectToRoute('cimeb_scheduling_turnos_index', $id > 0 ? ['edit' => $id] : []);
        }

        return $this->redirectToRoute('cimeb_scheduling_turnos_index');
    }

    #[Route('/{id}/delete', name: 'delete', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function delete(Request $request, int $id): RedirectResponse
    {
        $unidade = $this->currentUnidade();
        if ($unidade !== null && $this->isCsrfTokenValid(self::CSRF_ID, (string) $request->request->get('_token'))) {
            $turno = $this->turnoService->findInUnidade($id, $unidade);
            if ($turno !== null) {
                $this->turnoService->remove($turno);
                $this->addFlash('success', 'Turno removido.');
            }
        }

        return $this->redirectToRoute('cimeb_scheduling_turnos_index');
    }

    private function currentUnidade(): ?UnidadeInterface
    {
        $user = $this->getUser();

        return $user instanceof Usuario ? $user->getLotacao()?->getUnidade() : null;
    }

    /** @return ServicoInterface[] */
    private function servicosDaUnidade(UnidadeInterface $unidade): array
    {
        $servicos = [];
        foreach ($this->em->getRepository(ServicoUnidade::class)->findBy(['unidade' => $unidade]) as $su) {
            $servico = $su->getServico();
            if ($servico instanceof Servico && $servico->getDeletedAt() === null) {
                $servicos[$servico->getId()] = $servico;
            }
        }
        uasort($servicos, static fn (ServicoInterface $a, ServicoInterface $b): int => strcmp(
            (string) $a->getNome(),
            (string) $b->getNome(),
        ));

        return array_values($servicos);
    }

    private function findServicoDaUnidade(UnidadeInterface $unidade, int $id): ?ServicoInterface
    {
        foreach ($this->servicosDaUnidade($unidade) as $servico) {
            if ($servico->getId() === $id) {
                return $servico;
            }
        }

        return null;
    }
}
