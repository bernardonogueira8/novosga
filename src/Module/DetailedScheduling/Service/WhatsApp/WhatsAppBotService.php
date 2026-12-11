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

namespace App\Module\DetailedScheduling\Service\WhatsApp;

use App\Entity\Agendamento;
use App\Entity\AgendamentoDetalhe;
use App\Entity\AgendaTurno;
use App\Entity\AgendaWhatsAppNotificacao;
use App\Entity\AgendaWhatsAppSessao;
use App\Module\DetailedScheduling\Service\AgendaGradeService;
use App\Repository\AgendamentoDetalheRepository;
use App\Repository\AgendaWhatsAppSessaoRepository;
use App\Service\MercureService;
use App\Service\PhoneNormalizer;
use App\Service\WhatsAppSettingsService;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;
use Throwable;

/**
 * Self-service WhatsApp scheduling state machine (confirm, autonomous reschedule, cancel).
 */
class WhatsAppBotService
{
    public function __construct(
        private readonly ClockInterface $clock,
        private readonly EntityManagerInterface $em,
        private readonly AgendaWhatsAppSessaoRepository $sessaoRepository,
        private readonly AgendamentoDetalheRepository $detalheRepository,
        private readonly AgendaGradeService $gradeService,
        private readonly WhatsAppSettingsService $settingsService,
        private readonly WhatsAppGatewayInterface $gateway,
        private readonly PhoneNormalizer $phoneNormalizer,
        private readonly MercureService $mercureService,
    ) {
    }

    /**
     * Handles an incoming WhatsApp text message and returns the reply text sent back to the patient.
     *
     * @return array{phone: string, state: string, reply: string, action: string}
     */
    public function handleIncoming(string $rawPhone, string $rawText, bool $sendReply = true): array
    {
        $phone = $this->phoneNormalizer->normalize($rawPhone);
        $text = trim($rawText);
        $lower = mb_strtolower($text);

        if (!$this->phoneNormalizer->isValid($phone)) {
            return [
                'phone' => $phone,
                'state' => 'INVALID',
                'reply' => 'Telefone inválido.',
                'action' => 'ignored',
            ];
        }

        $now = $this->clock->now();
        $sessao = $this->sessaoRepository->findByTelefone($phone);
        if ($sessao !== null && $sessao->getExpiraEm() < $now) {
            $sessao
                ->setEstado(AgendaWhatsAppSessao::ESTADO_AGUARDANDO_ACAO)
                ->setContexto([]);
        }

        $agendamento = $this->resolveTargetAgendamento($phone, $sessao);
        if ($agendamento === null) {
            $reply = 'Não encontramos nenhum agendamento futuro ativo vinculado a este número. '
                . 'Caso precise de ajuda, entre em contato com a recepção da unidade.';

            return $this->finalize($phone, null, $reply, 'no_booking', $sendReply);
        }

        if ($sessao === null) {
            $sessao = (new AgendaWhatsAppSessao())
                ->setTelefone($phone)
                ->setAgendamento($agendamento)
                ->setEstado(AgendaWhatsAppSessao::ESTADO_AGUARDANDO_ACAO)
                ->setContexto([]);
            $this->em->persist($sessao);
        }

        $sessao->setAgendamento($agendamento);
        $sessao->setExpiraEm($now->modify('+30 minutes'));

        $state = $sessao->getEstado();
        $action = 'menu';

        if ($lower === 'menu' || $lower === 'voltar' || $lower === 'inicio' || $lower === 'início') {
            $sessao->setEstado(AgendaWhatsAppSessao::ESTADO_AGUARDANDO_ACAO)->setContexto([]);
            $reply = $this->buildMainMenu($agendamento);
            $this->em->flush();

            return $this->finalize($phone, $sessao, $reply, 'menu', $sendReply);
        }

        if ($state === AgendaWhatsAppSessao::ESTADO_AGUARDANDO_ACAO) {
            [$reply, $action] = $this->handleMainAction($sessao, $agendamento, $lower);
        } elseif ($state === AgendaWhatsAppSessao::ESTADO_ESCOLHENDO_DIA) {
            [$reply, $action] = $this->handleChooseDay($sessao, $agendamento, $text);
        } elseif ($state === AgendaWhatsAppSessao::ESTADO_ESCOLHENDO_HORARIO) {
            [$reply, $action] = $this->handleChooseSlot($sessao, $agendamento, $text);
        } elseif ($state === AgendaWhatsAppSessao::ESTADO_CONFIRMANDO_TROCA) {
            [$reply, $action] = $this->handleConfirmSwap($sessao, $agendamento, $lower);
        } elseif ($state === AgendaWhatsAppSessao::ESTADO_CONFIRMANDO_CANCELAMENTO) {
            [$reply, $action] = $this->handleConfirmCancel($sessao, $agendamento, $lower);
        } else {
            $sessao->setEstado(AgendaWhatsAppSessao::ESTADO_AGUARDANDO_ACAO)->setContexto([]);
            $reply = $this->buildMainMenu($agendamento);
        }

        $this->em->persist($sessao);
        $this->em->flush();

        return $this->finalize($phone, $sessao, $reply, $action, $sendReply);
    }

    /** @return array{0: string, 1: string} */
    private function handleMainAction(AgendaWhatsAppSessao $sessao, Agendamento $ag, string $lower): array
    {
        $settings = $this->settingsService->load();

        if ($lower === '1' || str_contains($lower, 'confirm')) {
            $det = $this->detalheRepository->findByAgendamento($ag);
            if ($det !== null) {
                $det->setStatusConfirmacao(AgendamentoDetalhe::STATUS_CONFIRMADO_PACIENTE);
                $this->em->persist($det);
            }
            $sessao->setEstado(AgendaWhatsAppSessao::ESTADO_AGUARDANDO_ACAO)->setContexto([]);

            if ($ag->getUnidade() !== null && $ag->getData() !== null) {
                $this->mercureService->notificaAgenda($ag->getUnidade(), $ag->getData()->format('Y-m-d'));
            }

            $reply = sprintf(
                "Presença *confirmada* para *%s* em *%s às %s*!\n"
                . 'Leve documento com foto e CPF e chegue com 15 minutos de antecedência.',
                (string) $ag->getServico()?->getNome(),
                (string) $ag->getData()?->format('d/m/Y'),
                (string) $ag->getHora()?->format('H:i'),
            );
            $this->logReplyNotification(
                $ag,
                $sessao->getTelefone(),
                AgendaWhatsAppNotificacao::TIPO_CONFIRMACAO,
                $reply,
            );

            return [$reply, 'confirmed'];
        }

        if ($lower === '2' || str_contains($lower, 'reagend')) {
            $unidade = $ag->getUnidade();
            $servico = $ag->getServico();
            if ($unidade === null || $servico === null) {
                return ['Não foi possível consultar a grade para este agendamento.', 'error'];
            }

            // Validate minimum hours before appointment
            $tz = $unidade->getDateTimeZone();
            $nowLocal = $this->clock->now()->setTimezone($tz);
            $apptLocal = DateTimeImmutable::createFromFormat(
                '!Y-m-d H:i',
                sprintf('%s %s', $ag->getData()?->format('Y-m-d') ?? '', $ag->getHora()?->format('H:i') ?? '00:00'),
                $tz,
            );
            if ($apptLocal !== false && $settings->minHoursBeforeReschedule > 0) {
                $minLimit = $nowLocal->modify(sprintf('+%d hours', $settings->minHoursBeforeReschedule));
                if ($apptLocal < $minLimit) {
                    return [
                        sprintf(
                            'Não é possível reagendar pelo WhatsApp faltando menos de %d horas para o atendimento. '
                            . 'Procure a recepção da unidade.',
                            $settings->minHoursBeforeReschedule,
                        ),
                        'blocked_window',
                    ];
                }
            }

            // Find next 5 available days across current and next 2 months
            $availableDays = $this->findNextAvailableDays($unidade, $servico, $nowLocal, 5);
            if ($availableDays === []) {
                return ['No momento não há datas livres para reagendamento deste serviço.', 'no_days'];
            }

            $sessao
                ->setEstado(AgendaWhatsAppSessao::ESTADO_ESCOLHENDO_DIA)
                ->setContexto(['days' => $availableDays]);

            $lines = ["Escolha o *dia* desejado para *{$servico->getNome()}* respondendo com o número:"];
            foreach ($availableDays as $idx => $d) {
                $lines[] = sprintf('%d - %s (%d vaga(s) livre(s))', $idx + 1, $d['label'], $d['freeSlots']);
            }
            $lines[] = "\nOu digite *voltar* para cancelar.";

            return [implode("\n", $lines), 'choose_day'];
        }

        if ($settings->allowCancel && ($lower === '3' || str_contains($lower, 'cancel'))) {
            $sessao
                ->setEstado(AgendaWhatsAppSessao::ESTADO_CONFIRMANDO_CANCELAMENTO)
                ->setContexto([]);

            return [
                sprintf(
                    "Tem certeza que deseja *cancelar* seu agendamento de *%s* em *%s às %s*?\n\n"
                    . "1 - Sim, cancelar agendamento\n2 - Não, manter agendamento",
                    (string) $ag->getServico()?->getNome(),
                    (string) $ag->getData()?->format('d/m/Y'),
                    (string) $ag->getHora()?->format('H:i'),
                ),
                'confirm_cancel',
            ];
        }

        return [$this->buildMainMenu($ag), 'menu'];
    }

    /** @return array{0: string, 1: string} */
    private function handleChooseDay(AgendaWhatsAppSessao $sessao, Agendamento $ag, string $text): array
    {
        $ctx = $sessao->getContexto();
        /** @var array<int,array{date:string,label:string,freeSlots:int}> $days */
        $days = is_array($ctx['days'] ?? null) ? $ctx['days'] : [];
        $idx = ((int) $text) - 1;

        if (!isset($days[$idx])) {
            return ['Opção inválida. Responda com o número de um dos dias listados ou digite *voltar*.', 'invalid_day'];
        }

        $chosen = $days[$idx];
        $unidade = $ag->getUnidade();
        $servico = $ag->getServico();
        if ($unidade === null || $servico === null) {
            return ['Erro interno ao consultar horários.', 'error'];
        }

        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $chosen['date'], $unidade->getDateTimeZone());
        if ($date === false) {
            return ['Data inválida. Digite *voltar*.', 'error'];
        }

        $periods = $this->gradeService->getAvailableDayPeriods($unidade, $servico, $date);
        $slots = array_slice(
            array_merge($periods['manha'], $periods['tarde'], $periods['noite']),
            0,
            8,
        );

        if ($slots === []) {
            return ['As vagas desse dia acabaram de ser ocupadas. Escolha outro dia ou digite *voltar*.', 'no_slots'];
        }

        $sessao
            ->setEstado(AgendaWhatsAppSessao::ESTADO_ESCOLHENDO_HORARIO)
            ->setContexto([
                'days' => $days,
                'chosenDate' => $chosen['date'],
                'chosenLabel' => $chosen['label'],
                'slots' => $slots,
            ]);

        $lines = [sprintf('Horários disponíveis em *%s*:', $chosen['label'])];
        foreach ($slots as $i => $sl) {
            $lines[] = sprintf('%d - %s (%s)', $i + 1, $sl['time'], $sl['turnoNome']);
        }
        $lines[] = "\nResponda com o número do horário ou digite *voltar*.";

        return [implode("\n", $lines), 'choose_slot'];
    }

    /** @return array{0: string, 1: string} */
    private function handleChooseSlot(AgendaWhatsAppSessao $sessao, Agendamento $ag, string $text): array
    {
        $ctx = $sessao->getContexto();
        /** @var array<int,array{time:string,turnoId:int,turnoNome:string,index:int}> $slots */
        $slots = is_array($ctx['slots'] ?? null) ? $ctx['slots'] : [];
        $idx = ((int) $text) - 1;

        if (!isset($slots[$idx])) {
            return [
                'Opção inválida. Responda com o número de um dos horários listados ou digite *voltar*.',
                'invalid_slot',
            ];
        }

        $chosenSlot = $slots[$idx];
        $chosenLabel = (string) ($ctx['chosenLabel'] ?? '');

        $ctx['chosenSlot'] = $chosenSlot;
        $sessao
            ->setEstado(AgendaWhatsAppSessao::ESTADO_CONFIRMANDO_TROCA)
            ->setContexto($ctx);

        return [
            sprintf(
                "Confirma o reagendamento de *%s* para *%s às %s*?\n\n"
                . "1 - Sim, confirmar troca\n2 - Escolher outro horário",
                (string) $ag->getServico()?->getNome(),
                $chosenLabel,
                $chosenSlot['time'],
            ),
            'confirm_swap',
        ];
    }

    /** @return array{0: string, 1: string} */
    private function handleConfirmSwap(AgendaWhatsAppSessao $sessao, Agendamento $ag, string $lower): array
    {
        if ($lower === '2' || str_contains($lower, 'não') || str_contains($lower, 'nao')) {
            $sessao->setEstado(AgendaWhatsAppSessao::ESTADO_AGUARDANDO_ACAO)->setContexto([]);

            return ['Reagendamento cancelado. Seu horário atual foi mantido.', 'swap_aborted'];
        }

        if ($lower !== '1' && !str_contains($lower, 'sim') && !str_contains($lower, 'confirm')) {
            return ['Responda *1* para confirmar a troca ou *2* para voltar.', 'invalid_confirm'];
        }

        $ctx = $sessao->getContexto();
        $chosenDateStr = (string) ($ctx['chosenDate'] ?? '');
        /** @var array{time:string,turnoId:int}|null $chosenSlot */
        $chosenSlot = is_array($ctx['chosenSlot'] ?? null) ? $ctx['chosenSlot'] : null;

        $unidade = $ag->getUnidade();
        $servico = $ag->getServico();
        $paciente = $ag->getCliente();
        $turno = $chosenSlot !== null ? $this->em->find(AgendaTurno::class, (int) $chosenSlot['turnoId']) : null;

        if ($unidade === null || $servico === null || $paciente === null || $turno === null) {
            $sessao->setEstado(AgendaWhatsAppSessao::ESTADO_AGUARDANDO_ACAO)->setContexto([]);

            return ['Sessão expirada. Digite *2* para iniciar o reagendamento novamente.', 'error'];
        }

        $newDate = DateTimeImmutable::createFromFormat('!Y-m-d', $chosenDateStr, $unidade->getDateTimeZone());
        if ($newDate === false) {
            $sessao->setEstado(AgendaWhatsAppSessao::ESTADO_AGUARDANDO_ACAO)->setContexto([]);

            return ['Data inválida. Tente novamente.', 'error'];
        }

        $detOld = $this->detalheRepository->findByAgendamento($ag);

        try {
            $res = $this->gradeService->rescheduleOrScheduleReturn(
                $unidade,
                $servico,
                $turno,
                $newDate,
                $chosenSlot['time'],
                $paciente,
                $detOld?->getPrioridade(),
                null,
                $ag,
            );
            $newAg = $res['agendamento'];
            $newDet = $this->detalheRepository->findByAgendamento($newAg);
            if ($newDet !== null) {
                $newDet->setCanalOrigem(AgendamentoDetalhe::CANAL_WHATSAPP);
                $newDet->setStatusConfirmacao(AgendamentoDetalhe::STATUS_CONFIRMADO_PACIENTE);
                $this->em->persist($newDet);
            }

            $sessao
                ->setAgendamento($newAg)
                ->setEstado(AgendaWhatsAppSessao::ESTADO_AGUARDANDO_ACAO)
                ->setContexto([]);

            $reply = sprintf(
                "Reagendamento concluído com sucesso!\n\n"
                . "Serviço: *%s*\nNova data: *%s*\nNovo horário: *%s*\nUnidade: *%s*\n\n"
                . 'Leve documento com foto e CPF e chegue com 15 minutos de antecedência.',
                (string) $servico->getNome(),
                (string) $newAg->getData()?->format('d/m/Y'),
                (string) $newAg->getHora()?->format('H:i'),
                (string) $unidade->getNome(),
            );
            $this->logReplyNotification(
                $newAg,
                $sessao->getTelefone(),
                AgendaWhatsAppNotificacao::TIPO_REAGENDAMENTO,
                $reply,
            );

            return [$reply, 'rescheduled'];
        } catch (InvalidArgumentException) {
            $sessao->setEstado(AgendaWhatsAppSessao::ESTADO_AGUARDANDO_ACAO)->setContexto([]);

            return [
                'Este horário acabou de ser ocupado por outro paciente. Seu horário anterior foi preservado! '
                . 'Responda *2* para escolher outra opção.',
                'slot_taken',
            ];
        }
    }

    /** @return array{0: string, 1: string} */
    private function handleConfirmCancel(AgendaWhatsAppSessao $sessao, Agendamento $ag, string $lower): array
    {
        if ($lower === '2' || str_contains($lower, 'não') || str_contains($lower, 'nao')) {
            $sessao->setEstado(AgendaWhatsAppSessao::ESTADO_AGUARDANDO_ACAO)->setContexto([]);

            return ['Tudo certo! Seu agendamento foi mantido.', 'cancel_aborted'];
        }

        if ($lower !== '1' && !str_contains($lower, 'sim')) {
            return ['Responda *1* para confirmar o cancelamento ou *2* para manter.', 'invalid_confirm'];
        }

        $unidade = $ag->getUnidade();
        if ($unidade !== null) {
            $this->gradeService->cancelBooking($ag, $unidade);
        }
        $sessao
            ->setAgendamento(null)
            ->setEstado(AgendaWhatsAppSessao::ESTADO_AGUARDANDO_ACAO)
            ->setContexto([]);

        $reply = 'Seu agendamento foi *cancelado* e a vaga foi liberada. '
            . 'Caso precise de uma nova data, procure a unidade.';
        $this->logReplyNotification(
            $ag,
            $sessao->getTelefone(),
            AgendaWhatsAppNotificacao::TIPO_CANCELAMENTO,
            $reply,
        );

        return [$reply, 'canceled'];
    }

    private function resolveTargetAgendamento(string $phone, ?AgendaWhatsAppSessao $sessao): ?Agendamento
    {
        $sessionAg = $sessao?->getAgendamento();
        if ($sessionAg instanceof Agendamento && $sessionAg->getSituacao() === Agendamento::SITUACAO_AGENDADO) {
            return $sessionAg;
        }

        $todayStr = $this->clock->now()->format('Y-m-d');
        /** @var Agendamento[] $candidates */
        $candidates = $this->em->createQueryBuilder()
            ->select('a', 'c', 's', 'u')
            ->from(Agendamento::class, 'a')
            ->join('a.cliente', 'c')
            ->join('a.servico', 's')
            ->join('a.unidade', 'u')
            ->where('a.situacao = :sit')
            ->andWhere('a.data >= :today')
            ->setParameter('sit', Agendamento::SITUACAO_AGENDADO)
            ->setParameter('today', $todayStr)
            ->orderBy('a.data', 'ASC')
            ->addOrderBy('a.hora', 'ASC')
            ->setMaxResults(200)
            ->getQuery()
            ->getResult();

        foreach ($candidates as $ag) {
            $cPhone = $this->phoneNormalizer->normalize($ag->getCliente()?->getTelefone());
            if ($cPhone === $phone) {
                return $ag;
            }
        }

        return null;
    }

    /**
     * @return array<int,array{date:string,label:string,freeSlots:int}>
     */
    private function findNextAvailableDays(
        \Novosga\Entity\UnidadeInterface $unidade,
        \Novosga\Entity\ServicoInterface $servico,
        DateTimeImmutable $nowLocal,
        int $limit,
    ): array {
        $found = [];
        $todayStr = $nowLocal->format('Y-m-d');

        for ($monthOffset = 0; $monthOffset < 3 && count($found) < $limit; $monthOffset++) {
            $cursor = $nowLocal->modify('first day of this month')->modify(sprintf('+%d months', $monthOffset));
            $cal = $this->gradeService->getMonthlyCalendar(
                $unidade,
                (int) $cursor->format('Y'),
                (int) $cursor->format('n'),
                $servico,
            );
            foreach ($cal['days'] as $day) {
                $dStr = (string) $day['date'];
                $free = (int) $day['freeSlots'];
                if ($free > 0 && $dStr > $todayStr) {
                    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $dStr);
                    $found[] = [
                        'date' => $dStr,
                        'label' => $dt !== false ? $dt->format('d/m/Y') : $dStr,
                        'freeSlots' => $free,
                    ];
                    if (count($found) >= $limit) {
                        break;
                    }
                }
            }
        }

        return $found;
    }

    private function buildMainMenu(Agendamento $ag): string
    {
        $settings = $this->settingsService->load();
        $firstName = explode(' ', trim((string) ($ag->getCliente()?->getNome() ?? 'Paciente')))[0] ?: 'Paciente';
        $options = "1 - Confirmar presença\n2 - Reagendar";
        if ($settings->allowCancel) {
            $options .= "\n3 - Cancelar agendamento";
        }

        return sprintf(
            "Olá, %s! Seu próximo agendamento é *%s* em *%s às %s*.\n\n"
            . "Responda com o número da opção:\n%s",
            $firstName,
            (string) $ag->getServico()?->getNome(),
            (string) $ag->getData()?->format('d/m/Y'),
            (string) $ag->getHora()?->format('H:i'),
            $options,
        );
    }

    private function logReplyNotification(Agendamento $ag, string $phone, string $tipo, string $reply): void
    {
        $existing = $this->em->getRepository(AgendaWhatsAppNotificacao::class)->findOneBy([
            'agendamento' => $ag,
            'tipo' => $tipo,
        ]);
        $notif = $existing ?? (new AgendaWhatsAppNotificacao())
            ->setAgendamento($ag)
            ->setTipo($tipo);

        $notif
            ->setTelefone($phone)
            ->setMensagem($reply)
            ->setStatus(AgendaWhatsAppNotificacao::STATUS_RESPONDIDO)
            ->setEnviadoEm($this->clock->now());

        $this->em->persist($notif);
    }

    /** @return array{phone: string, state: string, reply: string, action: string} */
    private function finalize(
        string $phone,
        ?AgendaWhatsAppSessao $sessao,
        string $reply,
        string $action,
        bool $sendReply,
    ): array {
        if ($sendReply) {
            try {
                $this->gateway->sendText($phone, $reply);
            } catch (Throwable) {
                // Non-fatal on webhook reply; caller still receives reply text in JSON response.
            }
        }

        return [
            'phone' => $phone,
            'state' => $sessao?->getEstado() ?? 'NONE',
            'reply' => $reply,
            'action' => $action,
        ];
    }
}
