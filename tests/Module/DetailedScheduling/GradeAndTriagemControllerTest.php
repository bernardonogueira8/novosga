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
use App\Entity\AgendaExcecaoDiaria;
use App\Entity\AgendaTurno;
use App\Entity\Atendimento;
use App\Entity\Usuario;
use App\Module\DetailedScheduling\Dto\CreatePacienteDto;
use App\Module\DetailedScheduling\Service\AgendaTurnoService;
use App\Module\DetailedScheduling\Service\PacienteService;
use App\Security\UserProvider;
use App\Service\ExtraModulesSettingsService;
use App\Settings\ExtraModulesSettings;
use App\Tests\TestHelper;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use Novosga\Entity\ClienteInterface;
use Novosga\Entity\ServicoInterface;
use Novosga\Entity\UnidadeInterface;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;

/**
 * GradeAndTriagemControllerTest
 */
final class GradeAndTriagemControllerTest extends WebTestCase
{
    private ?EntityManagerInterface $em = null;
    private ?KernelBrowser $client = null;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $container = $this->client->getContainer();
        // 2026-12-11 is a Friday. 10:30:00 UTC = 07:30:00 America/Sao_Paulo (before 08:00 shift start)
        $container->set(ClockInterface::class, new MockClock('2026-12-11 10:30:00', new \DateTimeZone('UTC')));

        $this->em = $container->get(EntityManagerInterface::class);
        $this->client->disableReboot();

        TestHelper::removeTestData($this->em);

        $settingsService = $container->get(ExtraModulesSettingsService::class);
        $settingsService->save(new ExtraModulesSettings());
    }

    protected function tearDown(): void
    {
        if ($this->em !== null) {
            $user = TestHelper::getUser($this->em);
            if ($user instanceof Usuario) {
                $user->setAdmin(false);
                $this->em->persist($user);
                $this->em->flush();
            }
        }
        parent::tearDown();
    }

    public function testBookDuplicateCancelWaitlistAndDailyCapacityAdjust(): void
    {
        [$unidade, $servicoA, $servicoB] = $this->bootstrapUnitAndServices();
        $prioridadeNormal = TestHelper::createPrioridade($this->em, 'Normal', 0);
        $prioridadeIdoso = TestHelper::createPrioridade($this->em, 'Idoso 60+', 1);

        $turnoA = $this->createTurno($unidade, $servicoA, 'Manhã', [1, 2, 3, 4, 5], '08:00', '10:00', 8);
        $turnoB = $this->createTurno($unidade, $servicoB, 'Manhã', [1, 2, 3, 4, 5], '08:00', '10:00', 4);

        $paciente1 = $this->createPaciente('52998224725', 'Maria Aparecida Silva', '1958-04-12', '71999887766');
        $paciente2 = $this->createPaciente('11144477735', 'João Carlos Pereira', '1988-08-20', '71988776655');

        // 1. Calendar screen renders
        $this->client->request('GET', '/cimeb.scheduling/calendario/?ano=2026&mes=12&servico=' . $servicoA->getId());
        $this->assertResponseIsSuccessful();

        // 2. Daily grid renders
        $this->client->request('GET', '/cimeb.scheduling/grade/?data=2026-12-11&servico=' . $servicoA->getId());
        $this->assertResponseIsSuccessful();

        // 3. Book slot 08:15 for paciente1 on servicoA
        $this->client->jsonRequest('POST', '/cimeb.scheduling/grade/agendar', [
            'servicoId' => $servicoA->getId(),
            'turnoId' => $turnoA->getId(),
            'pacienteId' => $paciente1->getId(),
            'prioridadeId' => $prioridadeIdoso->getId(),
            'data' => '2026-12-11',
            'hora' => '08:15',
            'observacao' => 'Retorno clínico',
        ]);
        $this->assertResponseStatusCodeSame(201);
        $booked = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertSame('08:15', $booked['hora']);
        $agendamentoId = (int) $booked['id'];

        // 4. Reject duplicate booking for same patient + same service on same day
        $this->client->jsonRequest('POST', '/cimeb.scheduling/grade/agendar', [
            'servicoId' => $servicoA->getId(),
            'turnoId' => $turnoA->getId(),
            'pacienteId' => $paciente1->getId(),
            'prioridadeId' => $prioridadeIdoso->getId(),
            'data' => '2026-12-11',
            'hora' => '08:30',
        ]);
        $this->assertResponseStatusCodeSame(422);

        // 5. Allow booking for same patient on DIFFERENT service on same day
        $this->client->jsonRequest('POST', '/cimeb.scheduling/grade/agendar', [
            'servicoId' => $servicoB->getId(),
            'turnoId' => $turnoB->getId(),
            'pacienteId' => $paciente1->getId(),
            'prioridadeId' => $prioridadeIdoso->getId(),
            'data' => '2026-12-11',
            'hora' => '08:00',
        ]);
        $this->assertResponseStatusCodeSame(201);

        // 6. Reject booking on already occupied slot 08:15
        $this->client->jsonRequest('POST', '/cimeb.scheduling/grade/agendar', [
            'servicoId' => $servicoA->getId(),
            'turnoId' => $turnoA->getId(),
            'pacienteId' => $paciente2->getId(),
            'prioridadeId' => $prioridadeNormal->getId(),
            'data' => '2026-12-11',
            'hora' => '08:15',
        ]);
        $this->assertResponseStatusCodeSame(422);

        // 7. Adjust daily capacity via calendar form
        $crawler = $this->client->request(
            'GET',
            '/cimeb.scheduling/calendario/?ano=2026&mes=12&servico=' . $servicoA->getId(),
        );
        $token = (string) $crawler->filter('input[name="_token"]')->first()->attr('value');

        // Adjusting to 0 when 1 is already booked should NOT create exception
        $this->client->request('POST', '/cimeb.scheduling/calendario/ajustar-vagas', [
            '_token' => $token,
            'turno_id' => $turnoA->getId(),
            'data' => '2026-12-11',
            'vagas' => 0,
            'motivo' => 'Redução inválida',
        ]);
        $this->assertResponseRedirects();
        $this->assertCount(0, $this->em->getRepository(AgendaExcecaoDiaria::class)->findAll());

        // Adjusting to 10 succeeds
        $this->client->request('POST', '/cimeb.scheduling/calendario/ajustar-vagas', [
            '_token' => $token,
            'turno_id' => $turnoA->getId(),
            'data' => '2026-12-11',
            'vagas' => 10,
            'motivo' => 'Mutirão extra',
        ]);
        $this->assertResponseRedirects();
        $this->assertCount(1, $this->em->getRepository(AgendaExcecaoDiaria::class)->findAll());

        // 8. Add paciente2 to waitlist
        $this->client->jsonRequest('POST', '/cimeb.scheduling/grade/espera', [
            'servicoId' => $servicoA->getId(),
            'pacienteId' => $paciente2->getId(),
            'prioridadeId' => $prioridadeNormal->getId(),
            'data' => '2026-12-11',
            'faixaHoraria' => '08:00-09:00',
            'observacao' => 'Aguardando desistência',
        ]);
        $this->assertResponseStatusCodeSame(201);

        // 9. Cancel booking frees the slot
        $this->client->jsonRequest('POST', sprintf('/cimeb.scheduling/grade/agendamento/%d/cancelar', $agendamentoId));
        $this->assertResponseIsSuccessful();

        $this->em->clear();
        $canceled = $this->em->find(Agendamento::class, $agendamentoId);
        $this->assertSame('cancelado', $canceled?->getSituacao());
    }

    public function testTriagemSearchCheckinBlockOrderingAndSpontaneousDemand(): void
    {
        [$unidade, $servicoA] = $this->bootstrapUnitAndServices();
        $prioridadeNormal = TestHelper::createPrioridade($this->em, 'Normal', 0);
        $prioridadeIdoso = TestHelper::createPrioridade($this->em, 'Idoso 60+', 1);

        $turnoA = $this->createTurno($unidade, $servicoA, 'Manhã', [1, 2, 3, 4, 5], '08:00', '10:00', 8);

        $paciente = $this->createPaciente('52998224725', 'Maria Aparecida Silva', '1958-04-12', '71999887766');

        // Book slot 08:15 (inside 08:00-09:00 block)
        $this->client->jsonRequest('POST', '/cimeb.scheduling/grade/agendar', [
            'servicoId' => $servicoA->getId(),
            'turnoId' => $turnoA->getId(),
            'pacienteId' => $paciente->getId(),
            'prioridadeId' => $prioridadeIdoso->getId(),
            'data' => '2026-12-11',
            'hora' => '08:15',
        ]);
        $this->assertResponseStatusCodeSame(201);
        $booked = json_decode((string) $this->client->getResponse()->getContent(), true);
        $agendamentoId = (int) $booked['id'];

        // 1. Triagem screen renders
        $this->client->request('GET', '/cimeb.scheduling/triagem/');
        $this->assertResponseIsSuccessful();

        // 2. Search today's bookings by CPF and by Name
        $this->client->request('GET', '/cimeb.scheduling/triagem/buscar?q=52998224725');
        $this->assertResponseIsSuccessful();
        $search = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertCount(1, $search['agendamentos']);
        $this->assertSame('08:00 – 09:00', $search['agendamentos'][0]['bloco']);

        // 3. 1-click check-in issues ticket with dataAgendamento normalized to start of hourly block in UTC
        $this->client->jsonRequest('POST', sprintf('/cimeb.scheduling/triagem/checkin/%d', $agendamentoId), []);
        $this->assertResponseStatusCodeSame(201);
        $checkin = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertNotEmpty($checkin['senha']);
        $atendimentoId = (int) $checkin['atendimentoId'];

        $this->em->clear();
        $atendimento = $this->em->find(Atendimento::class, $atendimentoId);
        $this->assertNotNull($atendimento);
        // 08:00 America/Sao_Paulo (-03:00) == 11:00:00 UTC
        $this->assertSame('2026-12-11 11:00:00', $atendimento->getDataAgendamento()?->format('Y-m-d H:i:s'));

        $ag = $this->em->find(Agendamento::class, $agendamentoId);
        $this->assertSame(Agendamento::SITUACAO_CONFIRMADO, $ag?->getSituacao());

        // 4. Spontaneous demand succeeds when enabled (default)
        $this->client->jsonRequest('POST', '/cimeb.scheduling/triagem/espontanea', [
            'servicoId' => $servicoA->getId(),
            'prioridadeId' => $prioridadeNormal->getId(),
            'pacienteId' => $paciente->getId(),
        ]);
        $this->assertResponseStatusCodeSame(201);

        // 5. Disable spontaneous demand and retry -> 422 Unprocessable Entity
        $settingsService = static::getContainer()->get(ExtraModulesSettingsService::class);
        $settings = $settingsService->load();
        $settings->allowSpontaneousDemand = false;
        $settingsService->save($settings);

        $this->client->jsonRequest('POST', '/cimeb.scheduling/triagem/espontanea', [
            'servicoId' => $servicoA->getId(),
            'prioridadeId' => $prioridadeNormal->getId(),
            'pacienteId' => $paciente->getId(),
        ]);
        $this->assertResponseStatusCodeSame(422);
    }

    public function testQuickRescheduleReturnPeriodsAndNativeTriageHidden(): void
    {
        [$unidade, $servicoA] = $this->bootstrapUnitAndServices();
        $prioridadeNormal = TestHelper::createPrioridade($this->em, 'Normal', 0);

        // Native triage & scheduling are hidden when detailed scheduling is active
        $extService = static::getContainer()->get(ExtraModulesSettingsService::class);
        $this->assertTrue(
            $extService->isNativeModuleReplacedForUnidade(ExtraModulesSettings::NATIVE_TRIAGE_MODULE, $unidade),
        );
        $this->assertTrue(
            $extService->isNativeModuleReplacedForUnidade(ExtraModulesSettings::NATIVE_SCHEDULING_MODULE, $unidade),
        );

        // Configure Morning (08-10) and Afternoon (14-16) shifts on weekdays
        $turnoManha = $this->createTurno($unidade, $servicoA, 'Manhã', [1, 2, 3, 4, 5], '08:00', '10:00', 4);
        $turnoTarde = $this->createTurno($unidade, $servicoA, 'Tarde', [1, 2, 3, 4, 5], '14:00', '16:00', 4);

        $paciente = $this->createPaciente('52998224725', 'Maria Aparecida Silva', '1958-04-12', '71999887766');

        // Book today (2026-12-11) at 08:00
        $this->client->jsonRequest('POST', '/cimeb.scheduling/grade/agendar', [
            'servicoId' => $servicoA->getId(),
            'turnoId' => $turnoManha->getId(),
            'pacienteId' => $paciente->getId(),
            'prioridadeId' => $prioridadeNormal->getId(),
            'data' => '2026-12-11',
            'hora' => '08:00',
        ]);
        $this->assertResponseStatusCodeSame(201);
        $todayBookingId = (int) json_decode((string) $this->client->getResponse()->getContent(), true)['id'];

        // 1. Monthly availability for +1 month (Jan 2027) suggests an available date
        $this->client->request(
            'GET',
            sprintf(
                '/cimeb.scheduling/triagem/disponibilidade?servico=%d&ano=2027&mes=1&alvo=2027-01-11',
                $servicoA->getId(),
            ),
        );
        $this->assertResponseIsSuccessful();
        $avail = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertSame('2027-01-11', $avail['suggestedDate']);

        // 2. Day periods endpoint splits into Manhã and Tarde
        $this->client->request(
            'GET',
            sprintf('/cimeb.scheduling/triagem/horarios?servico=%d&data=2027-01-11', $servicoA->getId()),
        );
        $this->assertResponseIsSuccessful();
        $periods = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertCount(4, $periods['manha']);
        $this->assertCount(4, $periods['tarde']);

        // 3. Pending booking -> mode = 'reagendado' (cancels today and creates 2027-01-11 14:00)
        $this->client->jsonRequest('POST', '/cimeb.scheduling/triagem/reagendar', [
            'sourceAgendamentoId' => $todayBookingId,
            'pacienteId' => $paciente->getId(),
            'servicoId' => $servicoA->getId(),
            'turnoId' => $turnoTarde->getId(),
            'prioridadeId' => $prioridadeNormal->getId(),
            'data' => '2027-01-11',
            'hora' => '14:00',
        ]);
        $this->assertResponseStatusCodeSame(201);
        $rescheduled = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertSame('reagendado', $rescheduled['mode']);

        $this->em->clear();
        $oldAg = $this->em->find(Agendamento::class, $todayBookingId);
        $this->assertSame('cancelado', $oldAg?->getSituacao());

        // 4. Confirmed booking (after check-in) -> mode = 'retorno' (keeps today confirmed and creates 2027-02-11)
        $this->client->jsonRequest('POST', '/cimeb.scheduling/grade/agendar', [
            'servicoId' => $servicoA->getId(),
            'turnoId' => $turnoManha->getId(),
            'pacienteId' => $paciente->getId(),
            'prioridadeId' => $prioridadeNormal->getId(),
            'data' => '2026-12-11',
            'hora' => '08:00',
        ]);
        $this->assertResponseStatusCodeSame(201);
        $checkedInId = (int) json_decode((string) $this->client->getResponse()->getContent(), true)['id'];

        $this->client->jsonRequest('POST', sprintf('/cimeb.scheduling/triagem/checkin/%d', $checkedInId), []);
        $this->assertResponseStatusCodeSame(201);

        $this->client->jsonRequest('POST', '/cimeb.scheduling/triagem/reagendar', [
            'sourceAgendamentoId' => $checkedInId,
            'pacienteId' => $paciente->getId(),
            'servicoId' => $servicoA->getId(),
            'turnoId' => $turnoManha->getId(),
            'prioridadeId' => $prioridadeNormal->getId(),
            'data' => '2027-02-11',
            'hora' => '08:00',
        ]);
        $this->assertResponseStatusCodeSame(201);
        $ret = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertSame('retorno', $ret['mode']);

        $this->em->clear();
        $stillConfirmed = $this->em->find(Agendamento::class, $checkedInId);
        $this->assertSame(Agendamento::SITUACAO_CONFIRMADO, $stillConfirmed?->getSituacao());
    }

    /** @return array{0: UnidadeInterface, 1: ServicoInterface, 2: ServicoInterface} */
    private function bootstrapUnitAndServices(): array
    {
        $unidade = TestHelper::createUnidade($this->em, 'CIMEB Matriz', 'America/Sao_Paulo');
        $servicoA = TestHelper::createServico($this->em, 'Consulta Clínica');
        $servicoB = TestHelper::createServico($this->em, 'Exame Cardiológico');
        TestHelper::linkServicoUnidade($this->em, $servicoA, $unidade, 'CC');
        TestHelper::linkServicoUnidade($this->em, $servicoB, $unidade, 'EC');

        $perfil = TestHelper::createPerfil($this->em, 'Recepcao', [ExtraModulesSettings::MODULE_DETAILED_SCHEDULING]);

        /** @var Usuario $user */
        $user = TestHelper::getUser($this->em);
        TestHelper::linkUnidadeUsuario($this->em, $unidade, $user, $perfil);

        /** @var UserProvider $userProvider */
        $userProvider = static::getContainer()->get(UserProvider::class);
        $userProvider->loadLotacao($user);

        $this->client->loginUser($user);
        $this->client->request('GET', '/about');
        $sessionId = $this->client->getRequest()->getSession()->getId();
        $user->setSessionId($sessionId);
        $this->em->persist($user);
        $this->em->flush();

        $userProvider->loadLotacao($user);
        $this->client->loginUser($user);

        $settings = new ExtraModulesSettings();
        $settings->detailedSchedulingScope = ExtraModulesSettings::SCOPE_ALL_UNITS;
        static::getContainer()->get(ExtraModulesSettingsService::class)->save($settings);

        return [$unidade, $servicoA, $servicoB];
    }

    /** @param int[] $diasSemana */
    private function createTurno(
        UnidadeInterface $unidade,
        ServicoInterface $servico,
        string $nome,
        array $diasSemana,
        string $horaInicio,
        string $horaFim,
        int $totalVagas,
    ): AgendaTurno {
        $turno = (new AgendaTurno())
            ->setUnidade($unidade)
            ->setServico($servico)
            ->setNome($nome)
            ->setDiasSemana($diasSemana)
            ->setHoraInicio(new DateTime($horaInicio))
            ->setHoraFim(new DateTime($horaFim))
            ->setTotalVagas($totalVagas)
            ->setAtivo(true);

        /** @var AgendaTurnoService $turnoService */
        $turnoService = static::getContainer()->get(AgendaTurnoService::class);
        $turnoService->save($turno);

        return $turno;
    }

    private function createPaciente(string $cpf, string $nome, string $dob, string $phone): ClienteInterface
    {
        /** @var PacienteService $service */
        $service = static::getContainer()->get(PacienteService::class);

        return $service->create(new CreatePacienteDto(
            cpf: $cpf,
            nome: $nome,
            dataNascimento: $dob,
            telefone: $phone,
        ));
    }
}
