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

namespace App\Command;

use App\Entity\Agendamento;
use App\Entity\AgendamentoDetalhe;
use App\Entity\AgendaTurno;
use App\Entity\Cliente;
use App\Entity\Unidade;
use App\Module\DetailedScheduling\Service\AgendaGradeService;
use App\Module\DetailedScheduling\Service\AgendaTurnoService;
use App\Repository\AgendamentoRepository;
use App\Repository\ClienteRepository;
use App\Repository\PrioridadeRepository;
use App\Repository\UnidadeRepository;
use App\Service\MercureService;
use DateTime;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Novosga\Entity\ClienteInterface;
use Novosga\Entity\PrioridadeInterface;
use Novosga\Entity\ServicoInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Populates a day's hospital schedule grid with random existing patients for QA/demo testing.
 */
#[AsCommand(
    name: 'cimeb:seed:agenda-dia',
    description: 'Popula a agenda do dia (ou data informada) com pacientes da base nos turnos ativos.',
)]
class SeedAgendaDiaCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $clock,
        private readonly UnidadeRepository $unidadeRepository,
        private readonly ClienteRepository $clienteRepository,
        private readonly PrioridadeRepository $prioridadeRepository,
        private readonly AgendamentoRepository $agendamentoRepository,
        private readonly AgendaTurnoService $turnoService,
        private readonly AgendaGradeService $gradeService,
        private readonly MercureService $mercureService,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('data', 'd', InputOption::VALUE_REQUIRED, 'Data alvo (YYYY-MM-DD, padrão: hoje)', '')
            ->addOption('unidade', 'u', InputOption::VALUE_REQUIRED, 'ID de uma unidade específica', '0')
            ->addOption(
                'ocupacao',
                'o',
                InputOption::VALUE_REQUIRED,
                'Percentual de ocupação das vagas livres (1-100)',
                '60',
            )
            ->addOption(
                'incluir-encerrados',
                null,
                InputOption::VALUE_NONE,
                'Também popula horários já passados no dia atual (útil para testar Check-in na Triagem)',
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $dateOpt = trim((string) $input->getOption('data'));
        $unidadeId = (int) $input->getOption('unidade');
        $occupancyPct = max(1, min(100, (int) $input->getOption('ocupacao')));
        $includeElapsed = (bool) $input->getOption('incluir-encerrados');

        $unidades = $unidadeId > 0
            ? array_filter([$this->em->find(Unidade::class, $unidadeId)])
            : $this->unidadeRepository->findBy(['ativo' => true], ['nome' => 'ASC']);

        if ($unidades === []) {
            $io->error('Nenhuma unidade ativa encontrada.');

            return self::FAILURE;
        }

        /** @var Cliente[] $pacientes */
        $pacientes = $this->clienteRepository->findBy([], ['id' => 'DESC'], 500);
        if ($pacientes === []) {
            $io->error('Nenhum paciente cadastrado. Execute primeiro: php bin/console cimeb:seed:pacientes');

            return self::FAILURE;
        }

        $prioridades = $this->prioridadeRepository->findAtivas();
        $defaultPriority = $this->resolveNormalPriority($prioridades);
        if ($defaultPriority === null) {
            $io->error('Nenhuma prioridade ativa cadastrada.');

            return self::FAILURE;
        }

        $totalCreated = 0;
        $summaryRows = [];

        foreach ($unidades as $unidade) {
            $tz = $unidade->getDateTimeZone();
            $nowLocal = $this->clock->now()->setTimezone($tz);
            $targetDate = $dateOpt !== ''
                ? DateTimeImmutable::createFromFormat('!Y-m-d', $dateOpt, $tz)
                : $nowLocal->setTime(0, 0);

            if ($targetDate === false) {
                $io->error('Data inválida. Use o formato YYYY-MM-DD.');

                return self::FAILURE;
            }

            $turnos = $this->turnoService->listByUnidade($unidade);
            $servicosMap = [];
            foreach ($turnos as $t) {
                $srv = $t->getServico();
                if ($t->isAtivo() && $srv !== null && $srv->getId() !== null) {
                    $servicosMap[$srv->getId()] = $srv;
                }
            }

            if ($servicosMap === []) {
                $io->warning(sprintf(
                    'Unidade "%s" não possui turnos ativos configurados. Cadastre em Configurar Turnos.',
                    $unidade->getNome(),
                ));
                continue;
            }

            $dateStr = $targetDate->format('Y-m-d');

            foreach ($servicosMap as $servico) {
                $grid = $this->gradeService->getDailyGrid($unidade, $servico, $targetDate);
                $candidateSlots = [];

                foreach ($grid['shifts'] as $shift) {
                    /** @var AgendaTurno $turno */
                    $turno = $shift['turno'];
                    foreach ($shift['blocks'] as $block) {
                        $blockHour = (int) $block['hour'];
                        foreach ($block['slots'] as $slot) {
                            $status = (string) $slot['status'];
                            if ($status === 'livre' || ($includeElapsed && $status === 'encerrado')) {
                                $candidateSlots[] = [
                                    'turno' => $turno,
                                    'time' => (string) $slot['time'],
                                    'blockHour' => $blockHour,
                                ];
                            }
                        }
                    }
                }

                if ($candidateSlots === []) {
                    continue;
                }

                $targetCount = max(1, (int) round(count($candidateSlots) * ($occupancyPct / 100)));
                shuffle($candidateSlots);
                $chosenSlots = array_slice($candidateSlots, 0, $targetCount);
                usort($chosenSlots, static fn (array $a, array $b): int => strcmp($a['time'], $b['time']));

                $pool = $pacientes;
                shuffle($pool);
                $createdForService = 0;

                foreach ($chosenSlots as $slotData) {
                    $paciente = $this->pickEligiblePatient($pool, $servico, $targetDate);
                    if ($paciente === null) {
                        break;
                    }

                    $priority = $this->suggestPriorityByAge($paciente, $prioridades, $defaultPriority);
                    $this->persistDirectBooking(
                        $unidade,
                        $servico,
                        $slotData['turno'],
                        $targetDate,
                        $slotData['time'],
                        $slotData['blockHour'],
                        $paciente,
                        $priority,
                    );
                    $createdForService++;
                    $totalCreated++;
                }

                if ($createdForService > 0) {
                    $this->em->flush();
                    $summaryRows[] = [
                        (string) $unidade->getNome(),
                        (string) $servico->getNome(),
                        $targetDate->format('d/m/Y'),
                        $createdForService,
                        count($candidateSlots) - $createdForService,
                    ];
                }
            }

            $this->mercureService->notificaAgenda($unidade, $dateStr);
        }

        if ($totalCreated === 0) {
            $io->note(
                'Nenhum agendamento criado (sem vagas livres ou sem turnos ativos na data). '
                . 'Use --incluir-encerrados se os turnos de hoje já passaram.',
            );

            return self::SUCCESS;
        }

        $io->success(sprintf('%d agendamento(s) criado(s) com sucesso!', $totalCreated));
        $io->table(['Unidade', 'Serviço', 'Data', 'Agendados Agora', 'Vagas Restantes'], $summaryRows);

        return self::SUCCESS;
    }

    /**
     * @param Cliente[] $pool
     */
    private function pickEligiblePatient(
        array &$pool,
        ServicoInterface $servico,
        DateTimeImmutable $date,
    ): ?Cliente {
        while ($pool !== []) {
            $candidate = array_pop($pool);
            if (
                !$this->agendamentoRepository->hasActiveForClienteServicoDate(
                    (int) $candidate->getId(),
                    (int) $servico->getId(),
                    $date,
                )
            ) {
                return $candidate;
            }
        }

        return null;
    }

    private function persistDirectBooking(
        Unidade $unidade,
        ServicoInterface $servico,
        AgendaTurno $turno,
        DateTimeImmutable $date,
        string $slotTime,
        int $blockHour,
        ClienteInterface $paciente,
        PrioridadeInterface $prioridade,
    ): void {
        $ag = (new Agendamento())
            ->setUnidade($unidade)
            ->setServico($servico)
            ->setCliente($paciente)
            ->setData(new DateTime($date->format('Y-m-d')))
            ->setHora(new DateTime($slotTime . ':00'))
            ->setSituacao(Agendamento::SITUACAO_AGENDADO);

        $det = (new AgendamentoDetalhe())
            ->setAgendamento($ag)
            ->setTurno($turno)
            ->setPrioridade($prioridade)
            ->setBlocoHora(new DateTime(sprintf('%02d:00:00', $blockHour)))
            ->setTipoOrigem(AgendamentoDetalhe::ORIGEM_AGENDADO)
            ->setCanalOrigem(AgendamentoDetalhe::CANAL_RECEPCAO)
            ->setStatusConfirmacao(AgendamentoDetalhe::STATUS_PENDENTE);

        $this->em->persist($ag);
        $this->em->persist($det);
    }

    /** @param PrioridadeInterface[] $prioridades */
    private function resolveNormalPriority(array $prioridades): ?PrioridadeInterface
    {
        foreach ($prioridades as $p) {
            if ($p->getPeso() === 0) {
                return $p;
            }
        }

        return $prioridades[0] ?? null;
    }

    /** @param PrioridadeInterface[] $prioridades */
    private function suggestPriorityByAge(
        ClienteInterface $paciente,
        array $prioridades,
        PrioridadeInterface $fallback,
    ): PrioridadeInterface {
        $dob = $paciente->getDataNascimento();
        if ($dob === null) {
            return $fallback;
        }
        $age = (int) $dob->diff($this->clock->now())->y;

        if ($age >= 80) {
            foreach ($prioridades as $p) {
                if (str_contains(mb_strtolower((string) $p->getNome()), '80')) {
                    return $p;
                }
            }
        }
        if ($age >= 60) {
            foreach ($prioridades as $p) {
                if ($p->getPeso() > 0) {
                    return $p;
                }
            }
        }

        return $fallback;
    }
}
