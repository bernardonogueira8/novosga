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

use App\Entity\Servico;
use App\Entity\ServicoUnidade;
use App\Entity\Usuario;
use App\Module\DetailedScheduling\Service\AgendaGradeService;
use App\Module\DetailedScheduling\Service\AgendaTurnoService;
use DateTimeImmutable;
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
 * Monthly calendar of free days ("Dias Livres").
 */
#[Route('/calendario', name: 'cimeb_scheduling_calendario_')]
class CalendarioController extends AbstractController
{
    private const CSRF_ID = 'cimeb_scheduling';
    private const DOMAIN = 'CimebDetailedSchedulingBundle';

    public function __construct(
        private readonly AgendaGradeService $gradeService,
        private readonly AgendaTurnoService $turnoService,
        private readonly EntityManagerInterface $em,
        private readonly TranslatorInterface $translator,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route('/', name: 'index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $unidade = $this->currentUnidade();
        if ($unidade === null) {
            return $this->redirectToRoute('cimeb_scheduling_pacientes_page');
        }

        $nowLocal = $this->clock->now()->setTimezone($unidade->getDateTimeZone());
        $year = (int) $request->query->get('ano', $nowLocal->format('Y'));
        $month = (int) $request->query->get('mes', $nowLocal->format('n'));
        if ($month < 1 || $month > 12) {
            $month = (int) $nowLocal->format('n');
        }
        if ($year < 2000 || $year > 2100) {
            $year = (int) $nowLocal->format('Y');
        }

        $servicos = $this->servicosDaUnidade($unidade);
        $servicoId = (int) $request->query->get('servico', '0');
        $selectedServico = null;
        foreach ($servicos as $s) {
            if ($s->getId() === $servicoId) {
                $selectedServico = $s;
                break;
            }
        }

        $turnoId = (int) $request->query->get('turno', '0');
        $calendar = $this->gradeService->getMonthlyCalendar(
            $unidade,
            $year,
            $month,
            $selectedServico,
            $turnoId > 0 ? $turnoId : null,
        );

        $currentMonthDate = new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month));
        $prev = $currentMonthDate->modify('-1 month');
        $next = $currentMonthDate->modify('+1 month');

        $monthsPt = [
            1 => 'Janeiro', 2 => 'Fevereiro', 3 => 'Março', 4 => 'Abril',
            5 => 'Maio', 6 => 'Junho', 7 => 'Julho', 8 => 'Agosto',
            9 => 'Setembro', 10 => 'Outubro', 11 => 'Novembro', 12 => 'Dezembro',
        ];

        return $this->render('cimeb_scheduling/calendario.html.twig', [
            'activeNav' => 'calendario',
            'unidade' => $unidade,
            'calendar' => $calendar,
            'monthLabel' => sprintf('%s %d', $monthsPt[$month], $year),
            'prevYear' => (int) $prev->format('Y'),
            'prevMonth' => (int) $prev->format('n'),
            'nextYear' => (int) $next->format('Y'),
            'nextMonth' => (int) $next->format('n'),
            'servicos' => $servicos,
            'selectedServicoId' => $selectedServico?->getId() ?? 0,
            'turnos' => $this->turnoService->listByUnidade($unidade),
            'selectedTurnoId' => $turnoId,
            'todayStr' => $nowLocal->format('Y-m-d'),
        ]);
    }

    #[Route('/ajustar-vagas', name: 'adjust_capacity', methods: ['POST'])]
    public function adjustCapacity(Request $request): RedirectResponse
    {
        $unidade = $this->currentUnidade();
        if ($unidade === null || !$this->isCsrfTokenValid(self::CSRF_ID, (string) $request->request->get('_token'))) {
            return $this->redirectToRoute('cimeb_scheduling_calendario_index');
        }

        $turno = $this->turnoService->findInUnidade((int) $request->request->get('turno_id', '0'), $unidade);
        $dateRaw = trim((string) $request->request->get('data', ''));
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $dateRaw, $unidade->getDateTimeZone());

        if ($turno === null || $date === false) {
            $this->addFlash('error', 'Turno ou data inválidos.');

            return $this->redirectToRoute('cimeb_scheduling_calendario_index');
        }

        $user = $this->getUser();

        try {
            $this->gradeService->adjustDailyCapacity(
                $turno,
                $date,
                (int) $request->request->get('vagas', '0'),
                (string) $request->request->get('motivo', ''),
                $user instanceof Usuario ? $user : null,
            );
            $this->addFlash('success', 'Vagas ajustadas com sucesso para o dia selecionado.');
        } catch (InvalidArgumentException $e) {
            $this->addFlash('error', $this->translator->trans($e->getMessage(), [], self::DOMAIN));
        }

        return $this->redirectToRoute('cimeb_scheduling_calendario_index', [
            'ano' => (int) $date->format('Y'),
            'mes' => (int) $date->format('n'),
            'servico' => $turno->getServico()?->getId() ?? 0,
        ]);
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
}
