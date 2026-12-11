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

namespace App\Tests\Controller;

use App\Entity\AgendaTurno;
use App\Entity\Usuario;
use App\Module\DetailedScheduling\Dto\CreatePacienteDto;
use App\Module\DetailedScheduling\Service\AgendaTurnoService;
use App\Module\DetailedScheduling\Service\PacienteService;
use App\Security\UserProvider;
use App\Tests\TestHelper;
use DateTime;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;

/**
 * AtendimentoRetornoControllerTest
 */
final class AtendimentoRetornoControllerTest extends WebTestCase
{
    private ?EntityManagerInterface $em = null;
    private ?KernelBrowser $client = null;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $container = $this->client->getContainer();
        $container->set(ClockInterface::class, new MockClock('2026-12-11 13:00:00', new DateTimeZone('UTC')));

        $this->em = $container->get(EntityManagerInterface::class);
        $this->client->disableReboot();

        TestHelper::removeTestData($this->em);
    }

    public function testAttendanceUserCanScheduleQuickReturn(): void
    {
        $unidade = TestHelper::createUnidade($this->em, 'CIMEB Matriz', 'America/Sao_Paulo');
        $servico = TestHelper::createServico($this->em, 'Atendimento CEAF');
        $prioridade = TestHelper::createPrioridade($this->em, 'Normal', 0);
        TestHelper::linkServicoUnidade($this->em, $servico, $unidade, 'AC');

        // User has ONLY novosga.attendance (e.g. Farmacêutico / Médico)
        $perfil = TestHelper::createPerfil($this->em, 'Farmacêutico', ['novosga.attendance']);
        /** @var Usuario $user */
        $user = TestHelper::getUser($this->em);
        TestHelper::linkUnidadeUsuario($this->em, $unidade, $user, $perfil);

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

        $turnoTarde = (new AgendaTurno())
            ->setUnidade($unidade)
            ->setServico($servico)
            ->setNome('Tarde')
            ->setDiasSemana([1, 2, 3, 4, 5])
            ->setHoraInicio(new DateTime('14:00'))
            ->setHoraFim(new DateTime('16:00'))
            ->setTotalVagas(4)
            ->setAtivo(true);
        static::getContainer()->get(AgendaTurnoService::class)->save($turnoTarde);

        /** @var PacienteService $pacienteService */
        $pacienteService = static::getContainer()->get(PacienteService::class);
        $paciente = $pacienteService->create(new CreatePacienteDto(
            cpf: '52998224725',
            nome: 'Maria Aparecida Silva',
            dataNascimento: '1980-04-12',
            telefone: '(71) 99988-7766',
        ));

        // 1. Attendance screen renders with quick-return modal
        $crawler = $this->client->request('GET', '/novosga.attendance/');
        $this->assertResponseIsSuccessful();
        $this->assertCount(1, $crawler->filter('#modal-att-return'));

        // 2. Services endpoint
        $this->client->request('GET', '/novosga.attendance/retorno/servicos');
        $this->assertResponseIsSuccessful();

        // 3. Availability (+1m = Jan 2027)
        $this->client->request(
            'GET',
            sprintf(
                '/novosga.attendance/retorno/disponibilidade?servico=%d&ano=2027&mes=1&alvo=2027-01-11',
                $servico->getId(),
            ),
        );
        $this->assertResponseIsSuccessful();
        $avail = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertSame('2027-01-11', $avail['suggestedDate']);

        // 4. Day slots grouped by period
        $this->client->request(
            'GET',
            sprintf('/novosga.attendance/retorno/horarios?servico=%d&data=2027-01-11', $servico->getId()),
        );
        $this->assertResponseIsSuccessful();
        $slots = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertCount(4, $slots['tarde']);

        // 5. Book return in 1 click -> 201 Created
        $this->client->jsonRequest('POST', '/novosga.attendance/retorno/agendar', [
            'pacienteId' => $paciente->getId(),
            'servicoId' => $servico->getId(),
            'turnoId' => $turnoTarde->getId(),
            'prioridadeId' => $prioridade->getId(),
            'data' => '2027-01-11',
            'hora' => '14:00',
        ]);
        $this->assertResponseStatusCodeSame(201);
        $booked = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertSame('11/01/2027', $booked['dataBr']);
        $this->assertSame('14:00', $booked['hora']);
    }
}
