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

namespace App\Service;

use App\Entity\Metadata;
use App\Settings\ExtraModulesSettings;
use Novosga\Entity\UnidadeInterface;
use Novosga\Repository\MetadataRepositoryInterface;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * ExtraModulesSettingsService
 */
class ExtraModulesSettingsService
{
    private const NAMESPACE = 'novosga.extra_modules';
    private const NAME = 'settings';

    private ?ExtraModulesSettings $cached = null;

    public function __construct(
        private readonly NormalizerInterface $normalizer,
        private readonly DenormalizerInterface $denormalizer,
        private readonly MetadataRepositoryInterface $metadataRepository,
    ) {
    }

    public function load(): ExtraModulesSettings
    {
        if ($this->cached !== null) {
            return $this->cached;
        }

        /** @var Metadata|null $metadata */
        $metadata = $this->metadataRepository->findOneBy([
            'namespace' => self::NAMESPACE,
            'name' => self::NAME,
        ]);

        $raw = $metadata?->getValue();
        if (!is_array($raw)) {
            return $this->cached = new ExtraModulesSettings();
        }

        /** @var ExtraModulesSettings $settings */
        $settings = $this->denormalizer->denormalize($raw, ExtraModulesSettings::class);
        $settings->detailedSchedulingUnitIds = array_values(array_unique(array_map(
            static fn (mixed $id): int => (int) $id,
            $settings->detailedSchedulingUnitIds,
        )));

        return $this->cached = $settings;
    }

    public function save(ExtraModulesSettings $settings): void
    {
        $settings->detailedSchedulingUnitIds = array_values(array_unique(array_map(
            static fn (mixed $id): int => (int) $id,
            $settings->detailedSchedulingUnitIds,
        )));

        if ($settings->detailedSchedulingScope !== ExtraModulesSettings::SCOPE_SPECIFIC_UNITS) {
            $settings->detailedSchedulingUnitIds = [];
        }

        $value = $this->normalizer->normalize($settings);
        $this->metadataRepository->set(self::NAMESPACE, self::NAME, $value);
        $this->cached = $settings;
    }

    public function clearCache(): void
    {
        $this->cached = null;
    }

    public function isExtraModuleKey(string $moduleKey): bool
    {
        return $moduleKey === ExtraModulesSettings::MODULE_DETAILED_SCHEDULING;
    }

    public function isEnabledForUnidade(string $moduleKey, ?UnidadeInterface $unidade): bool
    {
        if ($moduleKey !== ExtraModulesSettings::MODULE_DETAILED_SCHEDULING) {
            return false;
        }

        $settings = $this->load();

        return match ($settings->detailedSchedulingScope) {
            ExtraModulesSettings::SCOPE_ALL_UNITS => true,
            ExtraModulesSettings::SCOPE_SPECIFIC_UNITS => $unidade !== null
                && $unidade->getId() !== null
                && in_array($unidade->getId(), $settings->detailedSchedulingUnitIds, true),
            default => false,
        };
    }

    public function isNativeModuleReplacedForUnidade(string $moduleKey, ?UnidadeInterface $unidade): bool
    {
        if (
            in_array(
                $moduleKey,
                [
                    ExtraModulesSettings::NATIVE_SCHEDULING_MODULE,
                    ExtraModulesSettings::NATIVE_TRIAGE_MODULE,
                ],
                true,
            )
        ) {
            return $this->isEnabledForUnidade(ExtraModulesSettings::MODULE_DETAILED_SCHEDULING, $unidade);
        }

        return false;
    }
}
