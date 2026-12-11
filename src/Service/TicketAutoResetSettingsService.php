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
use App\Repository\UnidadeMetadataRepository;
use App\Settings\TicketAutoResetSettings;
use DateTimeImmutable;
use Novosga\Entity\UnidadeInterface;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * Persists global auto-reset settings (metadata) and per-unit execution telemetry (unidades_metadata).
 */
class TicketAutoResetSettingsService
{
    public const NAMESPACE = 'novosga.ticket_reset';
    public const SETTINGS_NAME = 'settings';
    public const LAST_RUN_NAME = 'last_run';

    public function __construct(
        private readonly MetadataRepository $metadataRepository,
        private readonly UnidadeMetadataRepository $unidadeMetadataRepository,
        private readonly NormalizerInterface $normalizer,
        private readonly DenormalizerInterface $denormalizer,
    ) {
    }

    public function load(): TicketAutoResetSettings
    {
        $meta = $this->metadataRepository->get(self::NAMESPACE, self::SETTINGS_NAME);
        $raw = $meta?->getValue();
        if (!is_array($raw)) {
            return new TicketAutoResetSettings();
        }

        /** @var TicketAutoResetSettings $settings */
        $settings = $this->denormalizer->denormalize($raw, TicketAutoResetSettings::class);

        return $settings;
    }

    public function save(TicketAutoResetSettings $settings): void
    {
        $settings->time = $this->normalizeTime($settings->time);
        $settings->pendingMaxAgeHours = max(1, min(72, $settings->pendingMaxAgeHours));

        $value = $this->normalizer->normalize($settings);
        $this->metadataRepository->set(self::NAMESPACE, self::SETTINGS_NAME, $value);
    }

    /**
     * @return array{
     *     date: string,
     *     executedAt: string,
     *     archivedCount: int,
     *     expiredPendingCount: int,
     *     preservedPendingCount: int,
     *     status: string,
     *     error: ?string,
     * }|null
     */
    public function getLastRun(UnidadeInterface $unidade): ?array
    {
        $meta = $this->unidadeMetadataRepository->get($unidade, self::NAMESPACE, self::LAST_RUN_NAME);
        $raw = $meta?->getValue();
        if (!is_array($raw) || !isset($raw['date'], $raw['status'])) {
            return null;
        }

        return [
            'date' => (string) $raw['date'],
            'executedAt' => (string) ($raw['executedAt'] ?? ''),
            'archivedCount' => (int) ($raw['archivedCount'] ?? 0),
            'expiredPendingCount' => (int) ($raw['expiredPendingCount'] ?? 0),
            'preservedPendingCount' => (int) ($raw['preservedPendingCount'] ?? 0),
            'status' => (string) $raw['status'],
            'error' => isset($raw['error']) ? (string) $raw['error'] : null,
        ];
    }

    /**
     * @param array{
     *     date: string,
     *     executedAt: string,
     *     archivedCount: int,
     *     expiredPendingCount: int,
     *     preservedPendingCount: int,
     *     status: string,
     *     error: ?string,
     * } $data
     */
    public function saveLastRun(UnidadeInterface $unidade, array $data): void
    {
        $this->unidadeMetadataRepository->set($unidade, self::NAMESPACE, self::LAST_RUN_NAME, $data);
    }

    /**
     * Computes the next scheduled local execution for a unit.
     *
     * @param array{date:string,status:string}|null $lastRun
     */
    public function nextScheduledRun(
        UnidadeInterface $unidade,
        TicketAutoResetSettings $settings,
        DateTimeImmutable $nowUtc,
        ?array $lastRun,
    ): DateTimeImmutable {
        $tz = $unidade->getDateTimeZone();
        $nowLocal = $nowUtc->setTimezone($tz);
        [$hour, $minute] = $this->parseTime($settings->time);

        $todayTarget = $nowLocal->setTime($hour, $minute, 0);
        $todayStr = $nowLocal->format('Y-m-d');
        $alreadyRanToday = $lastRun !== null
            && $lastRun['status'] === 'ok'
            && $lastRun['date'] === $todayStr;

        if ($alreadyRanToday) {
            return $todayTarget->modify('+1 day');
        }

        return $todayTarget;
    }

    public function normalizeTime(string $raw): string
    {
        if (preg_match('/^(\d{1,2}):(\d{2})$/', trim($raw), $m) !== 1) {
            return '00:00';
        }
        $h = (int) $m[1];
        $min = (int) $m[2];
        if ($h < 0 || $h > 23 || $min < 0 || $min > 59) {
            return '00:00';
        }

        return sprintf('%02d:%02d', $h, $min);
    }

    /** @return array{0: int, 1: int} */
    public function parseTime(string $time): array
    {
        $norm = $this->normalizeTime($time);
        [$h, $m] = explode(':', $norm);

        return [(int) $h, (int) $m];
    }
}
