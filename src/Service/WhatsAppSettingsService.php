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

use App\Repository\MetadataRepository;
use App\Settings\WhatsAppSettings;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * Persists WhatsApp (OpenWA) settings in `metadata` (namespace `cimeb.whatsapp`).
 */
class WhatsAppSettingsService
{
    public const NAMESPACE = 'cimeb.whatsapp';
    public const NAME = 'settings';

    public function __construct(
        private readonly MetadataRepository $metadataRepository,
        private readonly NormalizerInterface $normalizer,
        private readonly DenormalizerInterface $denormalizer,
    ) {
    }

    public function load(): WhatsAppSettings
    {
        $meta = $this->metadataRepository->get(self::NAMESPACE, self::NAME);
        $raw = $meta?->getValue();
        if (!is_array($raw)) {
            return new WhatsAppSettings();
        }

        /** @var WhatsAppSettings $settings */
        $settings = $this->denormalizer->denormalize($raw, WhatsAppSettings::class);

        return $settings;
    }

    public function save(WhatsAppSettings $settings): void
    {
        $settings->sendWindowStart = $this->normalizeTime($settings->sendWindowStart, '08:00');
        $settings->sendWindowEnd = $this->normalizeTime($settings->sendWindowEnd, '18:00');
        $settings->maxReschedules = max(0, min(10, $settings->maxReschedules));
        $settings->minHoursBeforeReschedule = max(0, min(168, $settings->minHoursBeforeReschedule));
        $settings->openwaUrl = rtrim(trim($settings->openwaUrl), '/');

        $value = $this->normalizer->normalize($settings);
        $this->metadataRepository->set(self::NAMESPACE, self::NAME, $value);
    }

    private function normalizeTime(string $raw, string $default): string
    {
        if (preg_match('/^(\d{1,2}):(\d{2})$/', trim($raw), $m) !== 1) {
            return $default;
        }
        $h = (int) $m[1];
        $min = (int) $m[2];
        if ($h < 0 || $h > 23 || $min < 0 || $min > 59) {
            return $default;
        }

        return sprintf('%02d:%02d', $h, $min);
    }
}
