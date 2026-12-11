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
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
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
 * Daily hourly grid + 1-click patient search & booking screen ("Grade do Dia").
 */
#[Route('/grade', name: 'cimeb_scheduling_grade_')]
class GradeController extends AbstractController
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

    #[Route('/', name: 'index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $unidade = $this->currentUnidade();
        if ($unidade === null) {
            return $this->redirectToRoute('cimeb_scheduling_pacientes_page');
        }

        $tz = $unidade->getDateTimeZone();
        $nowLocal = $this->clock->now()->setTimezone($tz);
        $dateRaw = trim((string) $request->query->get('data', $nowLocal->format('Y-m-d')));
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $dateRaw, $tz) ?: $nowLocal->setTime(0, 0);

        $servicos = $this->servicosDaUnidade($unidade);
        $servicoId = (int) $request->query->get('servico', '0');
        $selectedServico = null;
        foreach ($servicos as $s) {
            if ($s->getId() === $servicoId) {
                $selectedServico = $s;
                break;
            }
        }
        if ($selectedServico === null && $servicos !== []) {
            $selectedServico = $servicos[0];
        }

        $turnoId = (int) $request->query->get('turno', '0');
        $grid = $selectedServico !== null
            ? $this->gradeService->getDailyGrid($unidade, $selectedServico, $date, $turnoId > 0 ? $turnoId : null)
            : null;

        $prioridades = $this->em->getRepository(Prioridade::class)->findAtivas();

        return $this->render('cimeb_scheduling/grade.html.twig', [
            'activeNav' => 'grade',
            'unidade' => $unidade,
            'date' => $date,
            'prevDate' => $date->modify('-1 day')->format('Y-m-d'),
            'nextDate' => $date->modify('+1 day')->format('Y-m-d'),
            'servicos' => $servicos,
            'selectedServico' => $selectedServico,
            'grid' => $grid,
            'prioridades' => $prioridades,
        ]);
    }

    #[Route('/agendar', name: 'book', methods: ['POST'])]
    public function book(Request $request): JsonResponse
    {
        $unidade = $this->currentUnidade();
        if ($unidade === null) {
            return $this->json(['error' => 'Unidade não selecionada.'], Response::HTTP_FORBIDDEN);
        }

        /** @var array<string,mixed> $data */
        $data = json_decode((string) $request->getContent(), true) ?? [];
        $servico = $this->findServico($unidade, (int) ($data['servicoId'] ?? 0));
        $turno = $this->turnoService->findInUnidade((int) ($data['turnoId'] ?? 0), $unidade);
        $paciente = $this->em->find(Cliente::class, (int) ($data['pacienteId'] ?? 0));
        $prioridade = $this->em->find(Prioridade::class, (int) ($data['prioridadeId'] ?? 0));
        $date = DateTimeImmutable::createFromFormat(
            '!Y-m-d',
            trim((string) ($data['data'] ?? '')),
            $unidade->getDateTimeZone(),
        );
        $slotTime = trim((string) ($data['hora'] ?? ''));

        if ($servico === null || $turno === null || $paciente === null || $prioridade === null || $date === false) {
            return $this->json(
                ['error' => 'Dados incompletos para confirmar o agendamento.'],
                Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        $user = $this->getUser();

        try {
            $ag = $this->gradeService->bookSlot(
                $unidade,
                $servico,
                $turno,
                $date,
                $slotTime,
                $paciente,
                $prioridade,
                $user instanceof Usuario ? $user : null,
                (string) ($data['observacao'] ?? ''),
            );

            return $this->json([
                'id' => $ag->getId(),
                'data' => $ag->getData()?->format('Y-m-d'),
                'hora' => $ag->getHora()?->format('H:i'),
                'pacienteNome' => $paciente->getNome(),
                'prioridadeNome' => $prioridade->getNome(),
            ], Response::HTTP_CREATED);
        } catch (InvalidArgumentException $e) {
            return $this->json([
                'error' => $this->translator->trans($e->getMessage(), [], self::DOMAIN),
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    #[Route('/agendamento/{id}/cancelar', name: 'cancel', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function cancel(int $id): JsonResponse
    {
        $unidade = $this->currentUnidade();
        $ag = $this->em->find(Agendamento::class, $id);
        if ($unidade === null || $ag === null) {
            return $this->json(['error' => 'Agendamento não encontrado.'], Response::HTTP_NOT_FOUND);
        }

        try {
            $this->gradeService->cancelBooking($ag, $unidade);

            return $this->json(['success' => true]);
        } catch (InvalidArgumentException $e) {
            return $this->json([
                'error' => $this->translator->trans($e->getMessage(), [], self::DOMAIN),
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    #[Route('/espera', name: 'waitlist', methods: ['POST'])]
    public function waitlist(Request $request): JsonResponse
    {
        $unidade = $this->currentUnidade();
        if ($unidade === null) {
            return $this->json(['error' => 'Unidade não selecionada.'], Response::HTTP_FORBIDDEN);
        }

        /** @var array<string,mixed> $data */
        $data = json_decode((string) $request->getContent(), true) ?? [];
        $servico = $this->findServico($unidade, (int) ($data['servicoId'] ?? 0));
        $paciente = $this->em->find(Cliente::class, (int) ($data['pacienteId'] ?? 0));
        $prioridadeId = (int) ($data['prioridadeId'] ?? 0);
        $prioridade = $prioridadeId > 0 ? $this->em->find(Prioridade::class, $prioridadeId) : null;
        $date = DateTimeImmutable::createFromFormat(
            '!Y-m-d',
            trim((string) ($data['data'] ?? '')),
            $unidade->getDateTimeZone(),
        );

        if ($servico === null || $paciente === null || $date === false) {
            return $this->json(
                ['error' => 'Dados incompletos para registrar encaixe.'],
                Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        $entry = $this->gradeService->addToWaitlist(
            $unidade,
            $servico,
            $date,
            $paciente,
            $prioridade,
            (string) ($data['faixaHoraria'] ?? ''),
            (string) ($data['observacao'] ?? ''),
        );

        return $this->json([
            'id' => $entry->getId(),
            'pacienteNome' => $paciente->getNome(),
        ], Response::HTTP_CREATED);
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
