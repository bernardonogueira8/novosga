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

namespace App\Tests\Security;

use App\Entity\Lotacao;
use App\Entity\Metadata;
use App\Entity\Unidade;
use App\Entity\Usuario;
use App\Security\Voter\ModuleAccessVoter;
use App\Service\ExtraModulesSettingsService;
use App\Settings\ExtraModulesSettings;
use Novosga\Repository\MetadataRepositoryInterface;
use Novosga\Settings\InstalledModule;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;

/**
 * ModuleAccessVoterTest
 */
final class ModuleAccessVoterTest extends TestCase
{
    public function testNativeSchedulingHiddenWhenDetailedSchedulingActiveOnUnit(): void
    {
        $meta = (new Metadata())->setValue([
            'detailedSchedulingScope' => ExtraModulesSettings::SCOPE_SPECIFIC_UNITS,
            'detailedSchedulingUnitIds' => [10],
        ]);

        $repo = $this->createStub(MetadataRepositoryInterface::class);
        $repo->method('findOneBy')->willReturn($meta);

        $normalizer = new ObjectNormalizer();
        $settingsService = new ExtraModulesSettingsService($normalizer, $normalizer, $repo);
        $voter = new ModuleAccessVoter($settingsService);

        $unit10 = (new Unidade())->setId(10);
        $lotacao = (new Lotacao())->setUnidade($unit10);
        $admin = (new Usuario())->setAdmin(true)->setLotacao($lotacao);

        $token = $this->createStub(TokenInterface::class);
        $token->method('getUser')->willReturn($admin);

        $extraModule = $this->makeModule(ExtraModulesSettings::MODULE_DETAILED_SCHEDULING);
        $nativeModule = $this->makeModule(ExtraModulesSettings::NATIVE_SCHEDULING_MODULE);

        $this->assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote($token, $extraModule, ['view']));
        $this->assertSame(VoterInterface::ACCESS_DENIED, $voter->vote($token, $nativeModule, ['view']));
    }

    public function testExtraModuleHiddenWhenDisabledForUnit(): void
    {
        $repo = $this->createStub(MetadataRepositoryInterface::class);
        $repo->method('findOneBy')->willReturn(null);

        $normalizer = new ObjectNormalizer();
        $settingsService = new ExtraModulesSettingsService($normalizer, $normalizer, $repo);
        $voter = new ModuleAccessVoter($settingsService);

        $unit10 = (new Unidade())->setId(10);
        $lotacao = (new Lotacao())->setUnidade($unit10);
        $admin = (new Usuario())->setAdmin(true)->setLotacao($lotacao);

        $token = $this->createStub(TokenInterface::class);
        $token->method('getUser')->willReturn($admin);

        $extraModule = $this->makeModule(ExtraModulesSettings::MODULE_DETAILED_SCHEDULING);
        $nativeModule = $this->makeModule(ExtraModulesSettings::NATIVE_SCHEDULING_MODULE);

        $this->assertSame(VoterInterface::ACCESS_DENIED, $voter->vote($token, $extraModule, ['view']));
        $this->assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote($token, $nativeModule, ['view']));
    }

    private function makeModule(string $key): InstalledModule
    {
        return new InstalledModule(
            active: true,
            displayName: $key,
            description: '',
            key: $key,
            iconName: 'calendar',
            homeRoute: 'home',
            website: null,
            author: null,
        );
    }
}
