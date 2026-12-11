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

use App\Infrastructure\Storage\RelationalStorage;
use App\Repository\UnidadeRepository;
use App\Settings\TicketAutoResetSettings;
use DateTimeImmutable;
use Novosga\Entity\UnidadeInterface;
use Novosga\Event\PreTicketsResetEvent;
use Novosga\Event\TicketsResetEvent;
use Novosga\Infrastructure\StorageInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Throwable;

/**
 * Runs idempotent, timezone-aware automatic daily ticket resets with <= Xh pending preservation.
 */
class TicketAutoResetService
{
    public function __construct(
        private readonly ClockInterface $clock,
        private readonly UnidadeRepository $unidadeRepository,
        private readonly StorageInterface $storage,
        private readonly TicketAutoResetSettingsService $settingsService,
        private readonly EventDispatcherInterface $dispatcher,
        private readonly MercureService $mercureService,
        private readonly LockFactory $lockFactory,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Checks all active units (or a specific unit) and resets those due for today.
     *
     * @return array<int,array{
     *     unidadeId: int,
     *     unidadeNome: string,
     *     status: string,
     *     archivedCount: int,
     *     expiredPendingCount: int,
     *     preservedPendingCount: int,
     *     error: ?string,
     * }>
     */
    public function runDueUnits(bool $force = false, ?UnidadeInterface $onlyUnidade = null): array
    {
        $settings = $this->settingsService->load();
        if (!$force && !$settings->enabled) {
            return [];
        }

        $lock = $this->lockFactory->createLock('novosga_ticket_auto_reset', 300.0);
        if (!$lock->acquire(false)) {
            return [];
        }

        try {
            $units = $onlyUnidade !== null
                ? [$onlyUnidade]
                : $this->unidadeRepository->findBy(['ativo' => true], ['nome' => 'ASC']);

            $nowUtc = $this->clock->now();
            $results = [];

            foreach ($units as $unidade) {
                $unitResult = $this->processUnit($unidade, $settings, $nowUtc, $force);
                if ($unitResult !== null) {
                    $results[] = $unitResult;
                }
            }

            return $results;
        } finally {
            $lock->release();
        }
    }

    /**
     * @return array{
     *     unidadeId: int,
     *     unidadeNome: string,
     *     status: string,
     *     archivedCount: int,
     *     expiredPendingCount: int,
     *     preservedPendingCount: int,
     *     error: ?string,
     * }|null
     */
    private function processUnit(
        UnidadeInterface $unidade,
        TicketAutoResetSettings $settings,
        DateTimeImmutable $nowUtc,
        bool $force,
    ): ?array {
        $tz = $unidade->getDateTimeZone();
        $nowLocal = $nowUtc->setTimezone($tz);
        $todayStr = $nowLocal->format('Y-m-d');

        if (!$force) {
            [$hour, $minute] = $this->settingsService->parseTime($settings->time);
            $scheduledToday = $nowLocal->setTime($hour, $minute, 0);
            if ($nowLocal < $scheduledToday) {
                return null;
            }

            $lastRun = $this->settingsService->getLastRun($unidade);
            if ($lastRun !== null && $lastRun['status'] === 'ok' && $lastRun['date'] === $todayStr) {
                return null;
            }
        }

        try {
            $this->dispatcher->dispatch(new PreTicketsResetEvent($unidade, null, $nowUtc));

            if ($this->storage instanceof RelationalStorage) {
                $counts = $this->storage->acumularComPreservacao($unidade, $nowUtc, $settings->pendingMaxAgeHours);
            } else {
                $this->storage->acumularAtendimentos(null, $unidade, $nowUtc);
                $counts = [
                    'archivedCount' => 0,
                    'expiredPendingCount' => 0,
                    'preservedPendingCount' => 0,
                ];
            }

            $this->dispatcher->dispatch(new TicketsResetEvent($unidade, null, $nowUtc));
            $this->mercureService->notificaFilaUnidade($unidade);

            $this->settingsService->saveLastRun($unidade, [
                'date' => $todayStr,
                'executedAt' => $nowUtc->format(DATE_ATOM),
                'archivedCount' => $counts['archivedCount'],
                'expiredPendingCount' => $counts['expiredPendingCount'],
                'preservedPendingCount' => $counts['preservedPendingCount'],
                'status' => 'ok',
                'error' => null,
            ]);

            return [
                'unidadeId' => (int) $unidade->getId(),
                'unidadeNome' => (string) $unidade->getNome(),
                'status' => 'ok',
                'archivedCount' => $counts['archivedCount'],
                'expiredPendingCount' => $counts['expiredPendingCount'],
                'preservedPendingCount' => $counts['preservedPendingCount'],
                'error' => null,
            ];
        } catch (Throwable $e) {
            $this->logger->error('Automatic ticket reset failed for unit', [
                'unidadeId' => $unidade->getId(),
                'error' => $e->getMessage(),
            ]);

            $this->settingsService->saveLastRun($unidade, [
                'date' => $todayStr,
                'executedAt' => $nowUtc->format(DATE_ATOM),
                'archivedCount' => 0,
                'expiredPendingCount' => 0,
                'preservedPendingCount' => 0,
                'status' => 'error',
                'error' => mb_substr($e->getMessage(), 0, 255),
            ]);

            return [
                'unidadeId' => (int) $unidade->getId(),
                'unidadeNome' => (string) $unidade->getNome(),
                'status' => 'error',
                'archivedCount' => 0,
                'expiredPendingCount' => 0,
                'preservedPendingCount' => 0,
                'error' => $e->getMessage(),
            ];
        }
    }
}
