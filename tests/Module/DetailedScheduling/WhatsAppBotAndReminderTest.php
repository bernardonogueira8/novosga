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

namespace App\Tests\Module\DetailedScheduling;

use App\Entity\Agendamento;
use App\Entity\AgendamentoDetalhe;
use App\Entity\AgendaTurno;
use App\Entity\AgendaWhatsAppNotificacao;
use App\Entity\Unidade;
use App\Entity\Usuario;
use App\Module\DetailedScheduling\Dto\CreatePacienteDto;
use App\Module\DetailedScheduling\Service\AgendaGradeService;
use App\Module\DetailedScheduling\Service\AgendaTurnoService;
use App\Module\DetailedScheduling\Service\PacienteService;
use App\Module\DetailedScheduling\Service\WhatsApp\WhatsAppReminderService;
use App\Security\UserProvider;
use App\Service\ExtraModulesSettingsService;
use App\Service\WhatsAppSettingsService;
use App\Settings\ExtraModulesSettings;
use App\Settings\WhatsAppSettings;
use App\Tests\TestHelper;
use DateTime;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;

/**
 * WhatsAppBotAndReminderTest
 */
final class WhatsAppBotAndReminderTest extends WebTestCase
{
    private ?EntityManagerInterface $em = null;
    private ?KernelBrowser $client = null;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $container = $this->client->getContainer();
        // 2026-12-11 13:00:00 UTC == 10:00:00 America/Sao_Paulo (inside 08:00-18:00 commercial window)
        $container->set(ClockInterface::class, new MockClock('2026-12-11 13:00:00', new DateTimeZone('UTC')));

        $this->em = $container->get(EntityManagerInterface::class);
        $this->client->disableReboot();

        TestHelper::removeTestData($this->em);
        $this->em->getConnection()->executeStatement(
            'DELETE FROM metadata WHERE namespace = :ns',
            ['ns' => WhatsAppSettingsService::NAMESPACE],
        );
    }

    public function testReminderCadenceIdempotencyAndWebhookConfirmRescheduleCancel(): void
    {
        $unidade = TestHelper::createUnidade($this->em, 'CIMEB Matriz', 'America/Sao_Paulo');
        $servico = TestHelper::createServico($this->em, 'Consulta Clínica');
        $prioridade = TestHelper::createPrioridade($this->em, 'Normal', 0);
        TestHelper::linkServicoUnidade($this->em, $servico, $unidade, 'CC');

        $turno = (new AgendaTurno())
            ->setUnidade($unidade)
            ->setServico($servico)
            ->setNome('Manhã')
            ->setDiasSemana([1, 2, 3, 4, 5])
            ->setHoraInicio(new DateTime('08:00'))
            ->setHoraFim(new DateTime('10:00'))
            ->setTotalVagas(4)
            ->setAtivo(true);
        static::getContainer()->get(AgendaTurnoService::class)->save($turno);

        /** @var PacienteService $pacienteService */
        $pacienteService = static::getContainer()->get(PacienteService::class);
        $paciente = $pacienteService->create(new CreatePacienteDto(
            cpf: '52998224725',
            nome: 'Maria Aparecida Silva',
            dataNascimento: '1980-04-12',
            telefone: '(71) 99988-7766',
        ));

        // Book D+3 (2026-12-14, Monday) at 08:00
        /** @var AgendaGradeService $gradeService */
        $gradeService = static::getContainer()->get(AgendaGradeService::class);
        $ag = $gradeService->bookSlot(
            $unidade,
            $servico,
            $turno,
            new DateTimeImmutable('2026-12-14', $unidade->getDateTimeZone()),
            '08:00',
            $paciente,
            $prioridade,
            null,
            '',
        );

        // Configure WhatsApp enabled + dryRun + webhookSecret
        $waSettings = new WhatsAppSettings();
        $waSettings->enabled = true;
        $waSettings->dryRun = true;
        $waSettings->webhookSecret = 'segredo-test';
        static::getContainer()->get(WhatsAppSettingsService::class)->save($waSettings);

        // 1. Dispatch D-3 reminder (sync) -> 1 queued/sent, second run -> 0 queued (idempotent)
        /** @var WhatsAppReminderService $reminderService */
        $reminderService = static::getContainer()->get(WhatsAppReminderService::class);
        $stats1 = $reminderService->dispatchDueReminders(false, true);
        $this->assertSame(1, $stats1['queued']);

        $stats2 = $reminderService->dispatchDueReminders(false, true);
        $this->assertSame(0, $stats2['queued']);
        $this->assertSame(1, $stats2['skippedExisting']);

        $notifs = $this->em->getRepository(AgendaWhatsAppNotificacao::class)->findAll();
        $this->assertCount(1, $notifs);
        $this->assertSame(AgendaWhatsAppNotificacao::STATUS_ENVIADO, $notifs[0]->getStatus());
        $this->assertSame(AgendaWhatsAppNotificacao::TIPO_D3, $notifs[0]->getTipo());

        // 2. Webhook rejects wrong secret (401)
        $this->client->jsonRequest('POST', '/webhooks/whatsapp/openwa', [
            'from' => '5571999887766@c.us',
            'body' => '1',
        ]);
        $this->assertResponseStatusCodeSame(401);

        // 3. Patient confirms via webhook ("1") -> statusConfirmacao = CONFIRMADO_PACIENTE
        $this->client->jsonRequest('POST', '/webhooks/whatsapp/openwa', [
            'from' => '5571999887766@c.us',
            'body' => '1',
        ], ['HTTP_X_WEBHOOK_SECRET' => 'segredo-test']);
        $this->assertResponseIsSuccessful();
        $confResp = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertSame('confirmed', $confResp['action']);

        $this->em->clear();
        $det = $this->em->getRepository(AgendamentoDetalhe::class)->findOneBy(['agendamento' => $ag->getId()]);
        $this->assertSame(AgendamentoDetalhe::STATUS_CONFIRMADO_PACIENTE, $det?->getStatusConfirmacao());

        // 4. Autonomous reschedule flow: "2" -> choose day "2" -> choose slot "1" -> confirm "1"
        $this->client->jsonRequest('POST', '/webhooks/whatsapp/openwa', [
            'from' => '5571999887766@c.us',
            'body' => '2',
        ], ['HTTP_X_WEBHOOK_SECRET' => 'segredo-test']);
        $this->assertSame(
            'choose_day',
            json_decode((string) $this->client->getResponse()->getContent(), true)['action'],
        );

        $this->client->jsonRequest('POST', '/webhooks/whatsapp/openwa', [
            'from' => '5571999887766@c.us',
            'body' => '2',
        ], ['HTTP_X_WEBHOOK_SECRET' => 'segredo-test']);
        $this->assertSame(
            'choose_slot',
            json_decode((string) $this->client->getResponse()->getContent(), true)['action'],
        );

        $this->client->jsonRequest('POST', '/webhooks/whatsapp/openwa', [
            'from' => '5571999887766@c.us',
            'body' => '1',
        ], ['HTTP_X_WEBHOOK_SECRET' => 'segredo-test']);
        $this->assertSame(
            'confirm_swap',
            json_decode((string) $this->client->getResponse()->getContent(), true)['action'],
        );

        $this->client->jsonRequest('POST', '/webhooks/whatsapp/openwa', [
            'from' => '5571999887766@c.us',
            'body' => '1',
        ], ['HTTP_X_WEBHOOK_SECRET' => 'segredo-test']);
        $swapResp = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertSame('rescheduled', $swapResp['action']);

        // Old booking is canceled and new booking exists
        $this->em->clear();
        $oldAg = $this->em->find(Agendamento::class, $ag->getId());
        $this->assertSame('cancelado', $oldAg?->getSituacao());
        $activeBookings = $this->em->getRepository(Agendamento::class)->findBy([
            'situacao' => Agendamento::SITUACAO_AGENDADO,
        ]);
        $this->assertCount(1, $activeBookings);

        // 5. WhatsApp management page renders when module enabled
        $perfil = TestHelper::createPerfil($this->em, 'Recepcao', [ExtraModulesSettings::MODULE_DETAILED_SCHEDULING]);
        /** @var Usuario $user */
        $user = TestHelper::getUser($this->em);
        $unidadeManaged = $this->em->find(Unidade::class, $unidade->getId());
        $this->assertNotNull($unidadeManaged);
        TestHelper::linkUnidadeUsuario($this->em, $unidadeManaged, $user, $perfil);
        /** @var UserProvider $userProvider */
        $userProvider = static::getContainer()->get(UserProvider::class);
        $userProvider->loadLotacao($user);
        $this->client->loginUser($user);
        $this->client->request('GET', '/about');
        $sessionId = $this->client->getRequest()->getSession()->getId();
        /** @var Usuario $user */
        $user = TestHelper::getUser($this->em);
        $user->setSessionId($sessionId);
        $this->em->persist($user);
        $this->em->flush();
        $userProvider->loadLotacao($user);
        $this->client->loginUser($user);

        $ext = new ExtraModulesSettings();
        $ext->detailedSchedulingScope = ExtraModulesSettings::SCOPE_ALL_UNITS;
        static::getContainer()->get(ExtraModulesSettingsService::class)->save($ext);

        $this->client->request('GET', '/cimeb.scheduling/whatsapp/');
        $this->assertResponseIsSuccessful();
    }
}
