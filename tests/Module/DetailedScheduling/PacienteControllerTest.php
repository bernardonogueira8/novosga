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

use App\Entity\Usuario;
use App\Security\UserProvider;
use App\Service\ExtraModulesSettingsService;
use App\Settings\ExtraModulesSettings;
use App\Tests\TestHelper;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;

/**
 * PacienteControllerTest
 */
final class PacienteControllerTest extends WebTestCase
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

        // Reset extra module settings to default disabled before each test
        $settingsService = $container->get(ExtraModulesSettingsService::class);
        $settingsService->save(new ExtraModulesSettings());
    }

    public function testBlockedWhenExtraModuleDisabledForUnit(): void
    {
        $this->loginUserOnUnit();

        $this->client->request('GET', '/cimeb.scheduling/pacientes/search?q=Maria', server: [
            'HTTP_ACCEPT' => 'application/json',
        ]);

        $this->assertResponseStatusCodeSame(403);
    }

    public function testCreateSearchAndLookupPacienteWhenEnabled(): void
    {
        $unidade = $this->loginUserOnUnit();
        TestHelper::createPrioridade($this->em, 'Normal', 0);
        TestHelper::createPrioridade($this->em, 'Idoso 60+', 1);

        $settings = new ExtraModulesSettings();
        $settings->detailedSchedulingScope = ExtraModulesSettings::SCOPE_SPECIFIC_UNITS;
        $settings->detailedSchedulingUnitIds = [$unidade->getId()];
        static::getContainer()->get(ExtraModulesSettingsService::class)->save($settings);

        // Create paciente
        $this->client->jsonRequest('POST', '/cimeb.scheduling/pacientes', [
            'cpf' => '529.982.247-25',
            'nome' => 'Maria Aparecida Silva',
            'dataNascimento' => '1958-04-12',
            'telefone' => '(71) 99988-7766',
        ]);

        $this->assertResponseStatusCodeSame(201);
        $created = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertSame('52998224725', $created['paciente']['cpf']);
        $this->assertSame('529.982.247-25', $created['paciente']['cpfFormatado']);
        $this->assertSame(68, $created['paciente']['idade']);
        $this->assertSame('Idoso 60+', $created['paciente']['suggestedPriorityName']);

        // Duplicate CPF returns 409 Conflict
        $this->client->jsonRequest('POST', '/cimeb.scheduling/pacientes', [
            'cpf' => '52998224725',
            'nome' => 'Outro Nome',
            'dataNascimento' => '1990-01-01',
            'telefone' => '71988887777',
        ]);
        $this->assertResponseStatusCodeSame(409);

        // Invalid CPF returns 422
        $this->client->jsonRequest('POST', '/cimeb.scheduling/pacientes', [
            'cpf' => '111.111.111-11',
            'nome' => 'CPF Invalido',
            'dataNascimento' => '1990-01-01',
            'telefone' => '71988887777',
        ]);
        $this->assertResponseStatusCodeSame(422);

        // Search by name and CPF
        $this->client->request('GET', '/cimeb.scheduling/pacientes/search?q=Maria');
        $this->assertResponseIsSuccessful();
        $search = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertCount(1, $search['pacientes']);
        $this->assertSame('Maria Aparecida Silva', $search['pacientes'][0]['nome']);

        // Lookup by CPF finds local patient
        $this->client->request('GET', '/cimeb.scheduling/pacientes/lookup-cpf/52998224725');
        $this->assertResponseIsSuccessful();
        $lookup = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertTrue($lookup['found']);
        $this->assertSame('local', $lookup['source']);
    }

    private function loginUserOnUnit(): \Novosga\Entity\UnidadeInterface
    {
        $unidade = TestHelper::createUnidade($this->em, 'CIMEB Matriz', 'America/Sao_Paulo');
        $perfil = TestHelper::createPerfil($this->em, 'Recepcao', [ExtraModulesSettings::MODULE_DETAILED_SCHEDULING]);

        /** @var Usuario $user */
        $user = TestHelper::getUser($this->em);
        TestHelper::linkUnidadeUsuario($this->em, $unidade, $user, $perfil);

        /** @var UserProvider $userProvider */
        $userProvider = static::getContainer()->get(UserProvider::class);
        $userProvider->loadLotacao($user);

        // Sync session id with UserSessionIdSubscriber / SessionListener
        $this->client->loginUser($user);
        $this->client->request('GET', '/about');
        $sessionId = $this->client->getRequest()->getSession()->getId();
        $user->setSessionId($sessionId);
        $this->em->persist($user);
        $this->em->flush();

        // Reload lotacao + roles after flush and refresh login token
        $userProvider->loadLotacao($user);
        $this->client->loginUser($user);

        return $unidade;
    }
}
