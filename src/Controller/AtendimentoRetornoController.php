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

use App\Entity\Cliente;
use App\Entity\Prioridade;
use App\Entity\Servico;
use App\Entity\ServicoUnidade;
use App\Entity\Usuario;
use App\Module\DetailedScheduling\Service\AgendaGradeService;
use App\Module\DetailedScheduling\Service\AgendaTurnoService;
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
 * 2-click automatic return scheduling endpoints mounted under /novosga.attendance
 * so professionals (doctors, pharmacists, etc.) can schedule patient returns directly
 * from the Attendance screen without needing extra module roles.
 */
#[Route('/novosga.attendance/retorno', name: 'cimeb_attendance_return_')]
class AtendimentoRetornoController extends AbstractController
{
    private const DOMAIN = 'CimebDetailedSchedulingBundle';

    public function __construct(
        private readonly AgendaGradeService $gradeService,
        private readonly AgendaTurnoService $turnoService,
        private readonly EntityManagerInterface $em,
        private readonly TranslatorInterface $translator,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route('/servicos', name: 'services', methods: ['GET'])]
    public function services(): JsonResponse
    {
        $unidade = $this->currentUnidade();
        if ($unidade === null) {
            return $this->json(['servicos' => [], 'today' => $this->clock->now()->format('Y-m-d')]);
        }

        $today = $this->clock->now()->setTimezone($unidade->getDateTimeZone())->format('Y-m-d');
        $servicos = array_map(
            static fn (ServicoInterface $s): array => ['id' => $s->getId(), 'nome' => $s->getNome()],
            $this->servicosDaUnidade($unidade),
        );

        return $this->json(['servicos' => $servicos, 'today' => $today]);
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
        $firstWeekday = (int) $calendar['firstWeekday'];
        $leadingBlanks = $firstWeekday === 0 ? 6 : $firstWeekday - 1;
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
            $days[] = [
                'date' => $dStr,
                'day' => (int) $day['day'],
                'inMonth' => true,
                'status' => (string) $day['status'],
                'freeSlots' => $free,
                'totalSlots' => (int) $day['totalSlots'],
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

    #[Route('/agendar', name: 'book', methods: ['POST'])]
    public function book(Request $request): JsonResponse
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
        $date = DateTimeImmutable::createFromFormat(
            '!Y-m-d',
            trim((string) ($data['data'] ?? '')),
            $unidade->getDateTimeZone(),
        );
        $slotTime = trim((string) ($data['hora'] ?? ''));

        if ($servico === null || $turno === null || $paciente === null || $date === false || $slotTime === '') {
            return $this->json(
                ['error' => 'Dados incompletos para agendar o retorno.'],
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
                null,
            );
            $ag = $res['agendamento'];

            return $this->json([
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
