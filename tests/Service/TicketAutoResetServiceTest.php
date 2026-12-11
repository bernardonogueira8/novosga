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

namespace App\Tests\Service;

use App\Entity\Atendimento;
use App\Entity\AtendimentoHistorico;
use App\Entity\Contador;
use App\Entity\Usuario;
use App\Security\UserProvider;
use App\Service\AtendimentoService;
use App\Service\TicketAutoResetService;
use App\Service\TicketAutoResetSettingsService;
use App\Settings\TicketAutoResetSettings;
use App\Tests\TestHelper;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;

/**
 * TicketAutoResetServiceTest
 */
final class TicketAutoResetServiceTest extends WebTestCase
{
    private ?EntityManagerInterface $em = null;
    private ?KernelBrowser $client = null;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $container = $this->client->getContainer();
        // 2026-12-12 05:05:00 UTC == 2026-12-12 02:05:00 America/Sao_Paulo (-03:00)
        //                         == 2026-12-12 01:05:00 America/Manaus (-04:00)
        $container->set(ClockInterface::class, new MockClock('2026-12-12 05:05:00', new DateTimeZone('UTC')));

        $this->em = $container->get(EntityManagerInterface::class);
        $this->client->disableReboot();

        $this->cleanResetMeta();
        TestHelper::removeTestData($this->em);
        $this->em->getConnection()->executeStatement('DELETE FROM historico_atendimentos');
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
            $this->cleanResetMeta();
            $this->em->getConnection()->executeStatement('DELETE FROM historico_atendimentos');
        }
        parent::tearDown();
    }

    public function testHybridPolicyPreservesRecentPendingExpiresOldResetsCountersAndRespectsTimezone(): void
    {
        $unidadeSp = TestHelper::createUnidade($this->em, 'Hospital SP', 'America/Sao_Paulo');
        $unidadeMao = TestHelper::createUnidade($this->em, 'Hospital Manaus', 'America/Manaus');
        $servico = TestHelper::createServico($this->em, 'Triagem Geral');
        $prioridade = TestHelper::createPrioridade($this->em, 'Normal', 0);
        TestHelper::linkServicoUnidade($this->em, $servico, $unidadeSp, 'TG');
        TestHelper::linkServicoUnidade($this->em, $servico, $unidadeMao, 'TG');

        // Update existing counter created by linkServicoUnidade to 42 on SP unit
        $contador = $this->em->getRepository(Contador::class)->findOneBy([
            'unidade' => $unidadeSp->getId(),
            'servico' => $servico->getId(),
        ]);
        $this->assertNotNull($contador);
        $contador->setNumero(42);
        $this->em->persist($contador);

        // 1. Finished ticket (2h ago) -> MUST be archived
        $this->persistTicket(
            $unidadeSp,
            $servico,
            $prioridade,
            1,
            AtendimentoService::ATENDIMENTO_ENCERRADO,
            '2026-12-12 03:05:00',
        );
        // 2. Old pending ticket (9h ago, > 8h) -> MUST be expired/archived
        $this->persistTicket(
            $unidadeSp,
            $servico,
            $prioridade,
            2,
            AtendimentoService::SENHA_EMITIDA,
            '2026-12-11 20:00:00',
        );
        // 3. Recent pending ticket (2h ago, <= 8h) -> MUST be preserved active
        $recent = $this->persistTicket(
            $unidadeSp,
            $servico,
            $prioridade,
            3,
            AtendimentoService::SENHA_EMITIDA,
            '2026-12-12 03:05:00',
        );
        // 4. Ticket on Manaus unit (still 01:05 local < 02:00) -> MUST NOT run yet
        $manausTicket = $this->persistTicket(
            $unidadeMao,
            $servico,
            $prioridade,
            1,
            AtendimentoService::ATENDIMENTO_ENCERRADO,
            '2026-12-12 03:05:00',
        );
        $this->em->flush();

        $settings = new TicketAutoResetSettings();
        $settings->enabled = true;
        $settings->time = '02:00';
        $settings->pendingMaxAgeHours = 8;

        /** @var TicketAutoResetSettingsService $settingsService */
        $settingsService = static::getContainer()->get(TicketAutoResetSettingsService::class);
        $settingsService->save($settings);

        /** @var TicketAutoResetService $service */
        $service = static::getContainer()->get(TicketAutoResetService::class);
        $results = $service->runDueUnits(false);

        // Only SP unit ran (02:05 local >= 02:00); Manaus is still 01:05 local
        $this->assertCount(1, $results);
        $this->assertSame($unidadeSp->getId(), $results[0]['unidadeId']);
        $this->assertSame('ok', $results[0]['status']);
        $this->assertSame(1, $results[0]['archivedCount']);
        $this->assertSame(1, $results[0]['expiredPendingCount']);
        $this->assertSame(1, $results[0]['preservedPendingCount']);

        // Verify DB state
        $this->em->clear();
        $remainingSp = $this->em->getRepository(Atendimento::class)->findBy(['unidade' => $unidadeSp->getId()]);
        $this->assertCount(1, $remainingSp);
        $this->assertSame($recent->getId(), $remainingSp[0]->getId());

        $remainingMao = $this->em->getRepository(Atendimento::class)->findBy(['unidade' => $unidadeMao->getId()]);
        $this->assertCount(1, $remainingMao);
        $this->assertSame($manausTicket->getId(), $remainingMao[0]->getId());

        $archivedSp = $this->em->getRepository(AtendimentoHistorico::class)->findBy(['unidade' => $unidadeSp->getId()]);
        $this->assertCount(2, $archivedSp);

        // Counter MUST be reset to numero_inicial (1) even though 1 recent pending ticket was preserved
        $reloadedContador = $this->em->getRepository(Contador::class)->findOneBy([
            'unidade' => $unidadeSp->getId(),
            'servico' => $servico->getId(),
        ]);
        $this->assertSame(1, $reloadedContador?->getNumero());

        // Idempotency: running again on the same local day does NOT re-execute SP
        $secondRun = $service->runDueUnits(false);
        $this->assertSame([], $secondRun);
    }

    public function testAdminDadosSavesAutoResetSettings(): void
    {
        $unidade = TestHelper::createUnidade($this->em, 'CIMEB Matriz', 'America/Sao_Paulo');
        $perfil = TestHelper::createPerfil($this->em, 'Admin', []);

        /** @var Usuario $user */
        $user = TestHelper::getUser($this->em);
        $user->setAdmin(true);
        $this->em->persist($user);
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

        $crawler = $this->client->request('GET', '/admin/dados');
        $this->assertResponseIsSuccessful();
        $token = (string) $crawler->filter('input[name="_token"]')->first()->attr('value');

        $this->client->request('POST', '/admin/dados/auto-reset', [
            '_token' => $token,
            'enabled' => '1',
            'time' => '01:30',
            'pendingMaxAgeHours' => '6',
        ]);
        $this->assertResponseRedirects('/admin/dados');

        /** @var TicketAutoResetSettingsService $settingsService */
        $settingsService = static::getContainer()->get(TicketAutoResetSettingsService::class);
        $saved = $settingsService->load();
        $this->assertTrue($saved->enabled);
        $this->assertSame('01:30', $saved->time);
        $this->assertSame(6, $saved->pendingMaxAgeHours);
    }

    private function persistTicket(
        \Novosga\Entity\UnidadeInterface $unidade,
        \Novosga\Entity\ServicoInterface $servico,
        \Novosga\Entity\PrioridadeInterface $prioridade,
        int $numero,
        string $status,
        string $dtChegUtc,
    ): Atendimento {
        $at = (new Atendimento())
            ->setUnidade($unidade)
            ->setServico($servico)
            ->setPrioridade($prioridade)
            ->setStatus($status)
            ->setDataChegada(new DateTimeImmutable($dtChegUtc, new DateTimeZone('UTC')));
        $at->getSenha()
            ->setSigla('TG')
            ->setNumero($numero);

        $this->em->persist($at);

        return $at;
    }

    private function cleanResetMeta(): void
    {
        $conn = $this->em->getConnection();
        $conn->executeStatement(
            'DELETE FROM metadata WHERE namespace = :ns',
            ['ns' => TicketAutoResetSettingsService::NAMESPACE],
        );
        $conn->executeStatement(
            'DELETE FROM unidades_metadata WHERE namespace = :ns',
            ['ns' => TicketAutoResetSettingsService::NAMESPACE],
        );
    }
}
