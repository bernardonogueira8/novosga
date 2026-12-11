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

use App\Entity\AgendaFechamento;
use App\Entity\AgendaTurno;
use App\Entity\Usuario;
use App\Security\UserProvider;
use App\Service\ExtraModulesSettingsService;
use App\Settings\ExtraModulesSettings;
use App\Tests\TestHelper;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use Novosga\Entity\UnidadeInterface;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;

/**
 * Functional tests for TurnoController and FechamentoController.
 */
final class TurnoAndFechamentoControllerTest extends WebTestCase
{
    private ?EntityManagerInterface $em = null;
    private ?KernelBrowser $client = null;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $container = $this->client->getContainer();
        $container->set(ClockInterface::class, new MockClock('2026-12-11 12:00:00'));

        $this->em = $container->get(EntityManagerInterface::class);
        $this->client->disableReboot();

        TestHelper::removeTestData($this->em);

        $settings = new ExtraModulesSettings();
        $settings->detailedSchedulingScope = ExtraModulesSettings::SCOPE_ALL_UNITS;
        $container->get(ExtraModulesSettingsService::class)->save($settings);
    }

    protected function tearDown(): void
    {
        if ($this->em !== null && $this->em->isOpen()) {
            /** @var Usuario $user */
            $user = TestHelper::getUser($this->em);
            if ($user->isAdmin()) {
                $user->setAdmin(false);
                $this->em->persist($user);
                $this->em->flush();
            }
        }

        parent::tearDown();
    }

    public function testTurnosPreviewAndCrudFlow(): void
    {
        $unidade = $this->loginAdminOnUnit();
        $servico = TestHelper::createServico($this->em, 'Consulta Clínica');
        TestHelper::linkServicoUnidade($this->em, $servico, $unidade);

        // Preview JSON endpoint
        $this->client->request('GET', '/cimeb.scheduling/turnos/preview?inicio=8&fim=12&vagas=16');
        $this->assertResponseIsSuccessful();
        $preview = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertCount(4, $preview['blocks']);
        $this->assertSame(['08:00', '08:15', '08:30', '08:45'], $preview['blocks'][0]['times']);

        // Load screen and submit shift
        $crawler = $this->client->request('GET', '/cimeb.scheduling/turnos/');
        $this->assertResponseIsSuccessful();
        $token = (string) $crawler->filter('#turno-form input[name="_token"]')->attr('value');

        $this->client->request('POST', '/cimeb.scheduling/turnos/', [
            '_token' => $token,
            'servico' => $servico->getId(),
            'nome' => 'Turno Contínuo',
            'inicio' => 8,
            'fim' => 17,
            'vagas' => 36,
            'dias' => [1, 2, 3, 4, 5],
            'ativo' => '1',
        ]);
        $this->assertResponseRedirects('/cimeb.scheduling/turnos/');

        $turnos = $this->em->getRepository(AgendaTurno::class)->findAll();
        $this->assertCount(1, $turnos);
        $this->assertSame('Turno Contínuo', $turnos[0]->getNome());
        $this->assertSame(36, $turnos[0]->getTotalVagas());

        // Delete shift (soft delete)
        $turnoId = $turnos[0]->getId();
        $this->client->request('POST', sprintf('/cimeb.scheduling/turnos/%d/delete', $turnoId), [
            '_token' => $token,
        ]);
        $this->assertResponseRedirects('/cimeb.scheduling/turnos/');
        $this->em->clear();
        $reloaded = $this->em->find(AgendaTurno::class, $turnoId);
        $this->assertNotNull($reloaded?->getDeletedAt());
    }

    public function testFechamentoBlocksWhenAppointmentExistsAndImportsHolidays(): void
    {
        $unidade = $this->loginAdminOnUnit();
        $servico = TestHelper::createServico($this->em, 'Exames');
        TestHelper::linkServicoUnidade($this->em, $servico, $unidade);
        $cliente = TestHelper::createCliente($this->em, 'Maria Silva', '52998224725');
        TestHelper::createAgendamento(
            $this->em,
            $cliente,
            $unidade,
            $servico,
            new DateTime('2026-12-24'),
            new DateTime('09:00'),
        );

        $crawler = $this->client->request('GET', '/cimeb.scheduling/fechamentos/');
        $this->assertResponseIsSuccessful();
        $token = (string) $crawler->filter('#fechamento-form input[name="_token"]')->attr('value');

        // Attempt to close 2026-12-24 -> blocked with 422 and conflict list
        $this->client->request('POST', '/cimeb.scheduling/fechamentos/', [
            '_token' => $token,
            'escopo' => 'unidade',
            'inicio' => '2026-12-24',
            'fim' => '2026-12-24',
            'abrangencia' => AgendaFechamento::ABRANGENCIA_DIA_INTEIRO,
            'motivo' => AgendaFechamento::MOTIVO_FERIADO,
        ]);
        $this->assertResponseStatusCodeSame(422);
        $this->assertStringContainsString('Maria Silva', (string) $this->client->getResponse()->getContent());

        // Import holidays for 2027 (no conflicts) -> idempotent
        $this->client->request('POST', '/cimeb.scheduling/fechamentos/import', [
            '_token' => $token,
            'ano' => 2027,
            'escopo' => 'todas',
            'datas' => ['2027-01-01', '2027-07-02'],
        ]);
        $this->assertResponseRedirects('/cimeb.scheduling/fechamentos/?ano=2027');

        $fechamentos = $this->em->getRepository(AgendaFechamento::class)->findAll();
        $this->assertCount(2, $fechamentos);
        $this->assertNull($fechamentos[0]->getUnidade());

        // Re-importing same dates skips duplicates
        $this->client->request('POST', '/cimeb.scheduling/fechamentos/import', [
            '_token' => $token,
            'ano' => 2027,
            'escopo' => 'todas',
            'datas' => ['2027-01-01', '2027-07-02'],
        ]);
        $this->assertCount(2, $this->em->getRepository(AgendaFechamento::class)->findAll());
    }

    private function loginAdminOnUnit(): UnidadeInterface
    {
        $unidade = TestHelper::createUnidade($this->em, 'CIMEB Matriz', 'America/Sao_Paulo');

        /** @var Usuario $user */
        $user = TestHelper::getUser($this->em);
        $user->setAdmin(true);
        $this->em->persist($user);
        $this->em->flush();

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

        return $unidade;
    }
}
