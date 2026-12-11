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
use App\Entity\AgendaWhatsAppNotificacao;
use App\Message\SendWhatsAppNotificationMessage;
use App\Repository\AgendamentoDetalheRepository;
use App\Repository\AgendamentoRepository;
use App\Repository\AgendaWhatsAppNotificacaoRepository;
use App\Repository\UnidadeRepository;
use App\Service\PhoneNormalizer;
use App\Service\WhatsAppSettingsService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Throwable;

/**
 * Proactive D-3 / D-2 / D-1 WhatsApp reminder scheduler & dispatcher.
 */
class WhatsAppReminderService
{
    public function __construct(
        private readonly ClockInterface $clock,
        private readonly EntityManagerInterface $em,
        private readonly UnidadeRepository $unidadeRepository,
        private readonly AgendamentoRepository $agendamentoRepository,
        private readonly AgendamentoDetalheRepository $detalheRepository,
        private readonly AgendaWhatsAppNotificacaoRepository $notificacaoRepository,
        private readonly WhatsAppSettingsService $settingsService,
        private readonly WhatsAppGatewayInterface $gateway,
        private readonly PhoneNormalizer $phoneNormalizer,
        private readonly MessageBusInterface $messageBus,
    ) {
    }

    /**
     * Scans active units for appointments at D-3, D-2, and D-1 and queues idempotent WhatsApp reminders.
     *
     * @return array{queued: int, skippedWindow: int, skippedExisting: int, skippedNoPhone: int}
     */
    public function dispatchDueReminders(bool $ignoreWindow = false, bool $sendSync = false): array
    {
        $settings = $this->settingsService->load();
        $stats = [
            'queued' => 0,
            'skippedWindow' => 0,
            'skippedExisting' => 0,
            'skippedNoPhone' => 0,
        ];

        if (!$ignoreWindow && !$settings->enabled) {
            return $stats;
        }

        $nowUtc = $this->clock->now();
        $unidades = $this->unidadeRepository->findBy(['ativo' => true], ['nome' => 'ASC']);

        $milestones = [
            3 => AgendaWhatsAppNotificacao::TIPO_D3,
            2 => AgendaWhatsAppNotificacao::TIPO_D2,
            1 => AgendaWhatsAppNotificacao::TIPO_D1,
        ];

        foreach ($unidades as $unidade) {
            $tz = $unidade->getDateTimeZone();
            $nowLocal = $nowUtc->setTimezone($tz);
            $hhmm = $nowLocal->format('H:i');

            if (!$ignoreWindow && ($hhmm < $settings->sendWindowStart || $hhmm > $settings->sendWindowEnd)) {
                $stats['skippedWindow']++;
                continue;
            }

            foreach ($milestones as $daysAhead => $tipo) {
                $targetDate = $nowLocal->modify(sprintf('+%d days', $daysAhead))->setTime(0, 0);
                $agendamentos = $this->agendamentoRepository->findNonCanceledInRange(
                    $unidade,
                    $targetDate,
                    $targetDate,
                );

                $ids = array_values(array_filter(array_map(
                    static fn ($a): ?int => $a->getId(),
                    $agendamentos,
                )));
                $detalhes = $this->detalheRepository->mapByAgendamentoIds($ids);

                foreach ($agendamentos as $ag) {
                    if ($ag->getSituacao() !== Agendamento::SITUACAO_AGENDADO) {
                        continue;
                    }

                    $det = $detalhes[(int) $ag->getId()] ?? null;
                    $statusConf = $det?->getStatusConfirmacao() ?? AgendamentoDetalhe::STATUS_PENDENTE;

                    // Smart cadence: if already confirmed by patient, skip D-2 and send short reminder on D-1.
                    if ($statusConf === AgendamentoDetalhe::STATUS_CONFIRMADO_PACIENTE && $daysAhead === 2) {
                        continue;
                    }
                    if ($statusConf === AgendamentoDetalhe::STATUS_CANCELADO) {
                        continue;
                    }

                    if ($this->notificacaoRepository->existsForAgendamentoAndTipo($ag, $tipo)) {
                        $stats['skippedExisting']++;
                        continue;
                    }

                    $phone = $this->phoneNormalizer->normalize($ag->getCliente()?->getTelefone());
                    if (!$this->phoneNormalizer->isValid($phone)) {
                        $stats['skippedNoPhone']++;
                        continue;
                    }

                    $message = $this->buildReminderText(
                        $ag,
                        $daysAhead,
                        $statusConf === AgendamentoDetalhe::STATUS_CONFIRMADO_PACIENTE,
                        $settings->allowCancel,
                    );

                    $notif = (new AgendaWhatsAppNotificacao())
                        ->setAgendamento($ag)
                        ->setTipo($tipo)
                        ->setTelefone($phone)
                        ->setMensagem($message)
                        ->setStatus(AgendaWhatsAppNotificacao::STATUS_ENFILEIRADO);

                    $this->em->persist($notif);
                    $this->em->flush();

                    if ($sendSync) {
                        $this->deliverNotification((int) $notif->getId());
                    } else {
                        $this->messageBus->dispatch(new SendWhatsAppNotificationMessage((int) $notif->getId()));
                    }
                    $stats['queued']++;
                }
            }
        }

        return $stats;
    }

    public function deliverNotification(int $notificationId): void
    {
        $notif = $this->notificacaoRepository->find($notificationId);
        if ($notif === null || $notif->getStatus() === AgendaWhatsAppNotificacao::STATUS_ENVIADO) {
            return;
        }

        $notif->incrementTentativas();

        try {
            $this->gateway->sendText($notif->getTelefone(), $notif->getMensagem());
            $notif
                ->setStatus(AgendaWhatsAppNotificacao::STATUS_ENVIADO)
                ->setErro(null)
                ->setEnviadoEm($this->clock->now());
            $this->em->persist($notif);
            $this->em->flush();
        } catch (Throwable $e) {
            $notif
                ->setStatus(AgendaWhatsAppNotificacao::STATUS_FALHA)
                ->setErro(mb_substr($e->getMessage(), 0, 255));
            $this->em->persist($notif);
            $this->em->flush();

            throw $e;
        }
    }

    private function buildReminderText(
        \Novosga\Entity\AgendamentoInterface $ag,
        int $daysAhead,
        bool $alreadyConfirmed,
        bool $allowCancel,
    ): string {
        $fullName = trim((string) ($ag->getCliente()?->getNome() ?? 'Paciente'));
        $firstName = explode(' ', $fullName)[0] ?: 'Paciente';
        $servico = (string) ($ag->getServico()?->getNome() ?? 'Atendimento');
        $unidade = (string) ($ag->getUnidade()?->getNome() ?? 'Unidade de Saúde');
        $data = $ag->getData()?->format('d/m/Y') ?? '';
        $hora = $ag->getHora()?->format('H:i') ?? '';

        if ($alreadyConfirmed && $daysAhead === 1) {
            return sprintf(
                "Olá, %s! Lembramos que seu atendimento confirmado de *%s* é *amanhã (%s) às %s* na unidade *%s*.\n"
                . 'Leve documento com foto e CPF e chegue com 15 minutos de antecedência.',
                $firstName,
                $servico,
                $data,
                $hora,
                $unidade,
            );
        }

        $quando = $daysAhead === 1 ? 'amanhã' : sprintf('em %d dias', $daysAhead);
        $options = "1 - Confirmar presença\n2 - Reagendar";
        if ($allowCancel) {
            $options .= "\n3 - Cancelar agendamento";
        }

        return sprintf(
            "Olá, %s! *Lembrete de Agendamento (%s)*\n\n"
            . "Serviço: *%s*\nData: *%s* (%s)\nHorário: *%s*\n\n"
            . "Responda com o número da opção desejada:\n%s",
            $firstName,
            $unidade,
            $servico,
            $data,
            $quando,
            $hora,
            $options,
        );
    }
}
