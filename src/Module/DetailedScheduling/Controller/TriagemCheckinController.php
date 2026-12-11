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

use App\Entity\Agendamento;
use App\Entity\Cliente;
use App\Entity\Prioridade;
use App\Entity\Servico;
use App\Entity\ServicoUnidade;
use App\Entity\Usuario;
use App\Module\DetailedScheduling\Service\AgendaGradeService;
use App\Module\DetailedScheduling\Service\AgendaTurnoService;
use App\Service\ExtraModulesSettingsService;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Exception;
use Novosga\Entity\ServicoInterface;
use Novosga\Entity\UnidadeInterface;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Reception check-in & ticket issuance screen ("Triagem / Check-in").
 */
#[Route('/triagem', name: 'cimeb_scheduling_triagem_')]
class TriagemCheckinController extends AbstractController
{
    private const DOMAIN = 'CimebDetailedSchedulingBundle';

    public function __construct(
        private readonly AgendaGradeService $gradeService,
        private readonly AgendaTurnoService $turnoService,
        private readonly ExtraModulesSettingsService $extraModulesSettings,
        private readonly EntityManagerInterface $em,
        private readonly TranslatorInterface $translator,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route('/', name: 'index', methods: ['GET'])]
    public function index(): Response
    {
        $unidade = $this->currentUnidade();
        if ($unidade === null) {
            return $this->redirectToRoute('cimeb_scheduling_pacientes_page');
        }

        $today = $this->clock->now()->setTimezone($unidade->getDateTimeZone());

        return $this->render('cimeb_scheduling/triagem.html.twig', [
            'activeNav' => 'triagem',
            'unidade' => $unidade,
            'today' => $today,
            'agendamentosHoje' => $this->gradeService->searchTodayForCheckin($unidade, ''),
            'servicos' => $this->servicosDaUnidade($unidade),
            'prioridades' => $this->em->getRepository(Prioridade::class)->findAtivas(),
            'allowSpontaneous' => $this->extraModulesSettings->load()->allowSpontaneousDemand,
        ]);
    }

    #[Route('/buscar', name: 'search', methods: ['GET'])]
    public function search(Request $request): JsonResponse
    {
        $unidade = $this->currentUnidade();
        if ($unidade === null) {
            return $this->json(['agendamentos' => []]);
        }

        $term = (string) $request->query->get('q', '');

        return $this->json([
            'agendamentos' => $this->gradeService->searchTodayForCheckin($unidade, $term),
        ]);
    }

    #[Route('/checkin/{id}', name: 'checkin', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function checkin(Request $request, int $id): JsonResponse
    {
        $unidade = $this->currentUnidade();
        $user = $this->getUser();
        $ag = $this->em->find(Agendamento::class, $id);

        if ($unidade === null || !$user instanceof Usuario || $ag === null) {
            return $this->json(['error' => 'Agendamento não encontrado.'], Response::HTTP_NOT_FOUND);
        }

        /** @var array<string,mixed> $data */
        $data = json_decode((string) $request->getContent(), true) ?? [];
        $overrideId = (int) ($data['prioridadeId'] ?? 0);
        $override = $overrideId > 0 ? $this->em->find(Prioridade::class, $overrideId) : null;

        try {
            $atendimento = $this->gradeService->checkin($ag, $user, $unidade, $override);

            return $this->json([
                'atendimentoId' => $atendimento->getId(),
                'senha' => (string) $atendimento->getSenha(),
                'prioridade' => $atendimento->getPrioridade()?->getNome(),
                'paciente' => $atendimento->getCliente()?->getNome(),
            ], Response::HTTP_CREATED);
        } catch (Exception $e) {
            return $this->json([
                'error' => $this->translator->trans($e->getMessage(), [], self::DOMAIN),
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    #[Route('/espontanea', name: 'spontaneous', methods: ['POST'])]
    public function spontaneous(Request $request): JsonResponse
    {
        $unidade = $this->currentUnidade();
        $user = $this->getUser();
        if ($unidade === null || !$user instanceof Usuario) {
            return $this->json(['error' => 'Unidade não selecionada.'], Response::HTTP_FORBIDDEN);
        }

        /** @var array<string,mixed> $data */
        $data = json_decode((string) $request->getContent(), true) ?? [];
        $servico = $this->findServico($unidade, (int) ($data['servicoId'] ?? 0));
        $prioridade = $this->em->find(Prioridade::class, (int) ($data['prioridadeId'] ?? 0));
        $paciente = $this->em->find(Cliente::class, (int) ($data['pacienteId'] ?? 0));

        if ($servico === null || $prioridade === null || $paciente === null) {
            return $this->json(
                ['error' => 'Informe paciente, serviço e prioridade.'],
                Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        try {
            $atendimento = $this->gradeService->issueSpontaneousTicket(
                $unidade,
                $servico,
                $prioridade,
                $paciente,
                $user,
            );

            return $this->json([
                'atendimentoId' => $atendimento->getId(),
                'senha' => (string) $atendimento->getSenha(),
                'prioridade' => $atendimento->getPrioridade()?->getNome(),
                'prioridadeId' => $atendimento->getPrioridade()?->getId(),
                'paciente' => $atendimento->getCliente()?->getNome(),
                'pacienteId' => $atendimento->getCliente()?->getId(),
                'servicoId' => $servico->getId(),
                'servicoNome' => $servico->getNome(),
            ], Response::HTTP_CREATED);
        } catch (Exception $e) {
            return $this->json([
                'error' => $this->translator->trans($e->getMessage(), [], self::DOMAIN),
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    #[Route('/disponibilidade', name: 'availability', methods: ['GET'])]
    public function availability(Request $request): JsonResponse
    {
        $unidade = $this->currentUnidade();
        if ($unidade === null) {
            return $this->json(['days' => [], 'suggestedDate' => null]);
        }

        $tz = $unidade->getDateTimeZone();
        $nowLocal = $this->clock->now()->setTimezone($tz);
        $year = (int) $request->query->get('ano', $nowLocal->format('Y'));
        $month = (int) $request->query->get('mes', $nowLocal->format('n'));
        if ($month < 1 || $month > 12) {
            $month = (int) $nowLocal->format('n');
        }
        if ($year < 2000 || $year > 2100) {
            $year = (int) $nowLocal->format('Y');
        }

        $servico = $this->findServico($unidade, (int) $request->query->get('servico', '0'));
        if ($servico === null) {
            return $this->json(['days' => [], 'suggestedDate' => null]);
        }

        $calendar = $this->gradeService->getMonthlyCalendar($unidade, $year, $month, $servico);
        $targetStr = trim((string) $request->query->get('alvo', ''));
        $todayStr = $nowLocal->format('Y-m-d');
        $minDate = $targetStr !== '' && $targetStr >= $todayStr ? $targetStr : $todayStr;

        $days = [];
        $firstWeekday = (int) $calendar['firstWeekday']; // 0=Sun..6=Sat
        $leadingBlanks = $firstWeekday === 0 ? 6 : $firstWeekday - 1; // Seg..Dom grid
        for ($i = 0; $i < $leadingBlanks; $i++) {
            $days[] = [
                'date' => '',
                'day' => 0,
                'inMonth' => false,
                'status' => 'sem_grade',
                'freeSlots' => 0,
                'totalSlots' => 0,
            ];
        }

        $suggested = null;
        $firstFreeInMonth = null;

        foreach ($calendar['days'] as $day) {
            $dStr = (string) $day['date'];
            $free = (int) $day['freeSlots'];
            $total = (int) $day['totalSlots'];
            $status = (string) $day['status'];

            $days[] = [
                'date' => $dStr,
                'day' => (int) $day['day'],
                'inMonth' => true,
                'status' => $status,
                'freeSlots' => $free,
                'totalSlots' => $total,
            ];

            if ($free > 0 && $dStr >= $todayStr) {
                if ($firstFreeInMonth === null) {
                    $firstFreeInMonth = $dStr;
                }
                if ($suggested === null && $dStr >= $minDate) {
                    $suggested = $dStr;
                }
            }
        }

        $monthsPt = [
            1 => 'Janeiro', 2 => 'Fevereiro', 3 => 'Março', 4 => 'Abril',
            5 => 'Maio', 6 => 'Junho', 7 => 'Julho', 8 => 'Agosto',
            9 => 'Setembro', 10 => 'Outubro', 11 => 'Novembro', 12 => 'Dezembro',
        ];

        return $this->json([
            'year' => $year,
            'month' => $month,
            'monthLabel' => sprintf('%s %d', $monthsPt[$month], $year),
            'days' => $days,
            'suggestedDate' => $suggested ?? $firstFreeInMonth,
        ]);
    }

    #[Route('/horarios', name: 'day_slots', methods: ['GET'])]
    public function daySlots(Request $request): JsonResponse
    {
        $unidade = $this->currentUnidade();
        if ($unidade === null) {
            return $this->json(['manha' => [], 'tarde' => [], 'noite' => [], 'totalFree' => 0]);
        }

        $servico = $this->findServico($unidade, (int) $request->query->get('servico', '0'));
        $date = DateTimeImmutable::createFromFormat(
            '!Y-m-d',
            trim((string) $request->query->get('data', '')),
            $unidade->getDateTimeZone(),
        );

        if ($servico === null || $date === false) {
            return $this->json(['manha' => [], 'tarde' => [], 'noite' => [], 'totalFree' => 0]);
        }

        return $this->json($this->gradeService->getAvailableDayPeriods($unidade, $servico, $date));
    }

    #[Route('/reagendar', name: 'reschedule', methods: ['POST'])]
    public function reschedule(Request $request): JsonResponse
    {
        $unidade = $this->currentUnidade();
        $user = $this->getUser();
        if ($unidade === null || !$user instanceof Usuario) {
            return $this->json(['error' => 'Unidade não selecionada.'], Response::HTTP_FORBIDDEN);
        }

        /** @var array<string,mixed> $data */
        $data = json_decode((string) $request->getContent(), true) ?? [];
        $servico = $this->findServico($unidade, (int) ($data['servicoId'] ?? 0));
        $turno = $this->turnoService->findInUnidade((int) ($data['turnoId'] ?? 0), $unidade);
        $paciente = $this->em->find(Cliente::class, (int) ($data['pacienteId'] ?? 0));
        $prioridadeId = (int) ($data['prioridadeId'] ?? 0);
        $prioridade = $prioridadeId > 0 ? $this->em->find(Prioridade::class, $prioridadeId) : null;
        $sourceId = (int) ($data['sourceAgendamentoId'] ?? 0);
        $sourceAg = $sourceId > 0 ? $this->em->find(Agendamento::class, $sourceId) : null;
        $date = DateTimeImmutable::createFromFormat(
            '!Y-m-d',
            trim((string) ($data['data'] ?? '')),
            $unidade->getDateTimeZone(),
        );
        $slotTime = trim((string) ($data['hora'] ?? ''));

        if ($servico === null || $turno === null || $paciente === null || $date === false || $slotTime === '') {
            return $this->json(
                ['error' => 'Dados incompletos para confirmar o reagendamento/retorno.'],
                Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        try {
            $res = $this->gradeService->rescheduleOrScheduleReturn(
                $unidade,
                $servico,
                $turno,
                $date,
                $slotTime,
                $paciente,
                $prioridade,
                $user,
                $sourceAg,
            );
            $ag = $res['agendamento'];

            return $this->json([
                'mode' => $res['mode'],
                'id' => $ag->getId(),
                'data' => $ag->getData()?->format('Y-m-d'),
                'dataBr' => $ag->getData()?->format('d/m/Y'),
                'hora' => $ag->getHora()?->format('H:i'),
                'servicoNome' => $servico->getNome(),
                'pacienteNome' => $paciente->getNome(),
            ], Response::HTTP_CREATED);
        } catch (Exception $e) {
            return $this->json([
                'error' => $this->translator->trans($e->getMessage(), [], self::DOMAIN),
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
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
