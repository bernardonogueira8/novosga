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

use App\Entity\Metadata;
use App\Entity\Unidade;
use App\Service\ExtraModulesSettingsService;
use App\Settings\ExtraModulesSettings;
use Novosga\Repository\MetadataRepositoryInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;

/**
 * ExtraModulesSettingsServiceTest
 */
final class ExtraModulesSettingsServiceTest extends TestCase
{
    public function testDisabledByDefault(): void
    {
        $repo = $this->createStub(MetadataRepositoryInterface::class);
        $repo->method('findOneBy')->willReturn(null);

        $normalizer = new ObjectNormalizer();
        $service = new ExtraModulesSettingsService($normalizer, $normalizer, $repo);

        $unidade = (new Unidade())->setId(1);

        $this->assertFalse($service->isEnabledForUnidade(ExtraModulesSettings::MODULE_DETAILED_SCHEDULING, $unidade));
        $this->assertFalse(
            $service->isNativeModuleReplacedForUnidade(ExtraModulesSettings::NATIVE_SCHEDULING_MODULE, $unidade)
        );
    }

    public function testEnabledForAllUnitsReplacesNativeModule(): void
    {
        $meta = (new Metadata())->setValue([
            'detailedSchedulingScope' => ExtraModulesSettings::SCOPE_ALL_UNITS,
            'detailedSchedulingUnitIds' => [],
        ]);

        $repo = $this->createStub(MetadataRepositoryInterface::class);
        $repo->method('findOneBy')->willReturn($meta);

        $normalizer = new ObjectNormalizer();
        $service = new ExtraModulesSettingsService($normalizer, $normalizer, $repo);

        $unidade = (new Unidade())->setId(99);

        $this->assertTrue($service->isEnabledForUnidade(ExtraModulesSettings::MODULE_DETAILED_SCHEDULING, $unidade));
        $this->assertTrue(
            $service->isNativeModuleReplacedForUnidade(ExtraModulesSettings::NATIVE_SCHEDULING_MODULE, $unidade)
        );
    }

    public function testEnabledForSpecificUnitsOnly(): void
    {
        $meta = (new Metadata())->setValue([
            'detailedSchedulingScope' => ExtraModulesSettings::SCOPE_SPECIFIC_UNITS,
            'detailedSchedulingUnitIds' => [2, 5],
        ]);

        $repo = $this->createStub(MetadataRepositoryInterface::class);
        $repo->method('findOneBy')->willReturn($meta);

        $normalizer = new ObjectNormalizer();
        $service = new ExtraModulesSettingsService($normalizer, $normalizer, $repo);

        $unit1 = (new Unidade())->setId(1);
        $unit2 = (new Unidade())->setId(2);

        $this->assertFalse($service->isEnabledForUnidade(ExtraModulesSettings::MODULE_DETAILED_SCHEDULING, $unit1));
        $this->assertFalse(
            $service->isNativeModuleReplacedForUnidade(ExtraModulesSettings::NATIVE_SCHEDULING_MODULE, $unit1)
        );

        $this->assertTrue($service->isEnabledForUnidade(ExtraModulesSettings::MODULE_DETAILED_SCHEDULING, $unit2));
        $this->assertTrue(
            $service->isNativeModuleReplacedForUnidade(ExtraModulesSettings::NATIVE_SCHEDULING_MODULE, $unit2)
        );
    }
}
