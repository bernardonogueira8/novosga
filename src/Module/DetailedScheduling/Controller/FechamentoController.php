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

use App\Entity\AgendaFechamento;
use App\Entity\Servico;
use App\Entity\ServicoUnidade;
use App\Entity\Usuario;
use App\Module\DetailedScheduling\Exception\FechamentoConflictException;
use App\Module\DetailedScheduling\Service\AgendaTurnoService;
use App\Module\DetailedScheduling\Service\FechamentoService;
use App\Module\DetailedScheduling\Service\HolidayCalendar;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Novosga\Entity\ServicoInterface;
use Novosga\Entity\UnidadeInterface;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Schedule closure screen (feriados, inventário, etc).
 */
#[Route('/fechamentos', name: 'cimeb_scheduling_fechamentos_')]
class FechamentoController extends AbstractController
{
    private const CSRF_ID = 'cimeb_scheduling';
    private const DOMAIN = 'CimebDetailedSchedulingBundle';

    public function __construct(
        private readonly FechamentoService $fechamentoService,
        private readonly AgendaTurnoService $turnoService,
        private readonly HolidayCalendar $holidayCalendar,
        private readonly EntityManagerInterface $em,
        private readonly TranslatorInterface $translator,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route('/', name: 'index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        return $this->renderIndex((int) $request->query->get('ano', '0'));
    }

    #[Route('/', name: 'create', methods: ['POST'])]
    public function create(Request $request): Response
    {
        $unidade = $this->currentUnidade();
        if ($unidade === null || !$this->isCsrfTokenValid(self::CSRF_ID, (string) $request->request->get('_token'))) {
            return $this->redirectToRoute('cimeb_scheduling_index');
        }

        $allUnits = $request->request->get('escopo') === 'todas';
        if ($allUnits && !$this->isGranted('ROLE_ADMIN')) {
            $this->addFlash('error', $this->translator->trans('error.fechamento.all_units_admin', [], self::DOMAIN));

            return $this->redirectToRoute('cimeb_scheduling_fechamentos_index');
        }

        $servico = $this->findServico($unidade, (int) $request->request->get('servico', '0'));
        $turno = null;
        $turnoId = (int) $request->request->get('turno', '0');
        if ($turnoId > 0) {
            $turno = $this->turnoService->findInUnidade($turnoId, $unidade);
        }

        $f = (new AgendaFechamento())
            ->setUnidade($allUnits ? null : $unidade)
            ->setServico($servico)
            ->setTurno($turno)
            ->setDataInicio(FechamentoService::parseDate((string) $request->request->get('inicio')))
            ->setDataFim(FechamentoService::parseDate((string) $request->request->get('fim')))
            ->setAbrangencia((string) $request->request->get('abrangencia', AgendaFechamento::ABRANGENCIA_DIA_INTEIRO))
            ->setHoraInicio(FechamentoService::parseTime((string) $request->request->get('hora_inicio')))
            ->setHoraFim(FechamentoService::parseTime((string) $request->request->get('hora_fim')))
            ->setMotivoTipo((string) $request->request->get('motivo', ''))
            ->setMotivoOutros((string) $request->request->get('motivo_outros', ''))
            ->setObservacao(mb_substr(trim((string) $request->request->get('observacao', '')), 0, 255) ?: null);

        $user = $this->getUser();

        try {
            $this->fechamentoService->create($f, $user instanceof Usuario ? $user : null);
            $this->addFlash('success', 'Fechamento registrado na agenda!');
        } catch (FechamentoConflictException $e) {
            return $this->renderIndex(0, $e->getAgendamentos(), Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (InvalidArgumentException $e) {
            $this->addFlash('error', $this->translator->trans($e->getMessage(), [], self::DOMAIN));
        }

        return $this->redirectToRoute('cimeb_scheduling_fechamentos_index');
    }

    #[Route('/{id}/reopen', name: 'reopen', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function reopen(Request $request, int $id): RedirectResponse
    {
        $unidade = $this->currentUnidade();
        if ($unidade !== null && $this->isCsrfTokenValid(self::CSRF_ID, (string) $request->request->get('_token'))) {
            $f = $this->fechamentoService->find($id);
            $ownUnit = $f?->getUnidade()?->getId() === $unidade->getId();
            $global = $f !== null && $f->getUnidade() === null && $this->isGranted('ROLE_ADMIN');

            if ($f !== null && ($ownUnit || $global)) {
                $this->fechamentoService->reopen($f);
                $this->addFlash('success', 'Agenda reaberta.');
            }
        }

        return $this->redirectToRoute('cimeb_scheduling_fechamentos_index');
    }

    #[Route('/import', name: 'import', methods: ['POST'])]
    public function import(Request $request): RedirectResponse
    {
        $unidade = $this->currentUnidade();
        if ($unidade === null || !$this->isCsrfTokenValid(self::CSRF_ID, (string) $request->request->get('_token'))) {
            return $this->redirectToRoute('cimeb_scheduling_index');
        }

        $allUnits = $request->request->get('escopo') === 'todas';
        if ($allUnits && !$this->isGranted('ROLE_ADMIN')) {
            $this->addFlash('error', $this->translator->trans('error.fechamento.all_units_admin', [], self::DOMAIN));

            return $this->redirectToRoute('cimeb_scheduling_fechamentos_index');
        }

        $year = (int) $request->request->get('ano', '0');
        $dates = array_map('strval', $request->request->all('datas'));
        $user = $this->getUser();

        $result = $this->fechamentoService->importHolidays(
            $year,
            $allUnits ? null : $unidade,
            $dates,
            $user instanceof Usuario ? $user : null,
        );

        $message = sprintf('%d feriado(s) importado(s), %d já existia(m).', $result['created'], $result['skipped']);
        $this->addFlash('success', $message);

        foreach ($result['blocked'] as $date => $count) {
            $this->addFlash('error', sprintf(
                'Não foi possível fechar %s: existem %d paciente(s) agendado(s).',
                date('d/m/Y', (int) strtotime($date)),
                $count,
            ));
        }

        return $this->redirectToRoute('cimeb_scheduling_fechamentos_index', ['ano' => $year]);
    }

    /** @param \Novosga\Entity\AgendamentoInterface[] $conflicts */
    private function renderIndex(int $year, array $conflicts = [], int $status = Response::HTTP_OK): Response
    {
        $unidade = $this->currentUnidade();
        if ($unidade === null) {
            return $this->redirectToRoute('cimeb_scheduling_index');
        }

        $now = $this->clock->now();
        $year = $year >= 2000 && $year <= 2100 ? $year : (int) $now->format('Y');

        return $this->render('cimeb_scheduling/fechamentos.html.twig', [
            'activeNav' => 'fechamentos',
            'unidade' => $unidade,
            'fechamentos' => $this->fechamentoService->listUpcoming($unidade, $now),
            'turnos' => $this->turnoService->listByUnidade($unidade),
            'servicos' => $this->servicosDaUnidade($unidade),
            'ano' => $year,
            'feriados' => $this->holidayCalendar->forYear($year),
            'conflicts' => $conflicts,
            'canAllUnits' => $this->isGranted('ROLE_ADMIN'),
        ], new Response(status: $status));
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

        return array_values($servicos);
    }

    private function findServico(UnidadeInterface $unidade, int $id): ?ServicoInterface
    {
        foreach ($this->servicosDaUnidade($unidade) as $servico) {
            if ($servico->getId() === $id) {
                return $servico;
            }
        }

        return null;
    }
}
