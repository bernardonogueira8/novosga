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

use App\Entity\Painel;
use App\Entity\Usuario;
use App\Security\UserProvider;
use App\Service\PainelExtendedSettingsService;
use App\Settings\PainelExtendedSettings;
use App\Tests\TestHelper;
use Doctrine\ORM\EntityManagerInterface;
use Novosga\Service\PainelServiceInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * PainelExtendedControllerTest
 */
final class PainelExtendedControllerTest extends WebTestCase
{
    private ?EntityManagerInterface $em = null;
    private ?KernelBrowser $client = null;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->em = $this->client->getContainer()->get(EntityManagerInterface::class);
        $this->client->disableReboot();

        $this->cleanPanelTables();
        TestHelper::removeTestData($this->em);
    }

    protected function tearDown(): void
    {
        if ($this->em !== null) {
            $this->cleanPanelTables();
        }
        parent::tearDown();
    }

    public function testPublicShowAndAdvancedConfigPersistence(): void
    {
        $unidade = TestHelper::createUnidade($this->em, 'CIMEB Hospital', 'America/Sao_Paulo');
        $perfil = TestHelper::createPerfil($this->em, 'Operador Painel', ['novosga.panel']);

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

        /** @var PainelServiceInterface $painelService */
        $painelService = static::getContainer()->get(PainelServiceInterface::class);
        /** @var Painel $painel */
        $painel = $painelService->build()
            ->setNome('Recepção Principal')
            ->setUnidade($unidade);
        $painelService->save($painel);

        // 1. Advanced config GET renders
        $crawler = $this->client->request('GET', sprintf('/novosga.panel/%d/avancado', $painel->getId()));
        $this->assertResponseIsSuccessful();
        $token = (string) $crawler->filter('input[name="_token"]')->first()->attr('value');

        // 2. Save IPTV + speech + custom footer + dark sidebar colors
        $this->client->request('POST', sprintf('/novosga.panel/%d/avancado', $painel->getId()), [
            '_token' => $token,
            'locale' => 'pt_BR',
            'footerText' => 'Hospital CIMEB — Ala Sul',
            'showPatientName' => '1',
            'sidebarBgColorNormal' => '#0F172A',
            'sidebarFontColorNormal' => '#F8FAFC',
            'mediaEnabled' => '1',
            'mediaType' => PainelExtendedSettings::MEDIA_IPTV,
            'mediaUrl' => 'https://stream.example.org/live.m3u8',
            'mediaChannelName' => 'TV Saúde',
            'mediaInterval' => '15',
            'mediaMuted' => '1',
            'alert' => 'ding-dong.wav',
            'speech' => '1',
        ]);
        $this->assertResponseRedirects(sprintf('/novosga.panel/%d/avancado', $painel->getId()));

        /** @var PainelExtendedSettingsService $extService */
        $extService = static::getContainer()->get(PainelExtendedSettingsService::class);
        $loaded = $extService->load($painel);
        $this->assertSame('Hospital CIMEB — Ala Sul', $loaded->footerText);
        $this->assertSame(PainelExtendedSettings::MEDIA_IPTV, $loaded->mediaType);
        $this->assertSame('TV Saúde', $loaded->mediaChannelName);
        $this->assertSame('ding-dong.wav', $loaded->alert);
        $this->assertSame('#0F172A', $loaded->sidebarBgColorNormal);

        // 3. Public TV panel renders with saved config & demo mode flag
        $crawler = $this->client->request('GET', sprintf('/painel/%s?demo=1', $painel->getPublicId()));
        $this->assertResponseIsSuccessful();
        $this->assertSame('1', $crawler->filter('#app')->attr('data-demo'));

        $configRaw = $crawler->filter('#painel-config-json')->text();
        $decoded = json_decode($configRaw, true);
        $this->assertIsArray($decoded);
        $this->assertSame('Hospital CIMEB — Ala Sul', $decoded['footerText']);
        $this->assertSame('iptv', $decoded['mediaType']);
        $this->assertSame('ding-dong.wav', $decoded['alert']);
        $this->assertTrue($decoded['speech']);
    }

    private function cleanPanelTables(): void
    {
        $this->em->createQuery('DELETE FROM App\Entity\PainelMeta')->execute();
        $this->em->createQuery('DELETE FROM App\Entity\PainelServico')->execute();
        $this->em->createQuery('DELETE FROM App\Entity\Painel')->execute();
    }
}
