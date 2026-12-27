<?php

declare(strict_types=1);

namespace App\Storage\Console;

use App\PlatformRuntime\Scheduler\ScheduledJob;
use App\PlatformRuntime\Scheduler\SchedulerConfig;
use App\Storage\Infrastructure\BinaryCleanup;
use Closure;
use Generator;
use Throwable;

/** The scheduler retains this job across ticks. S3 continuation tokens never enter status records. */
final class OrphanInventoryJob
{
    /** @var Generator<int,int>|null */
    private ?Generator $scan = null;
    private int $total = 0;
    private int $pages = 0;
    private const CODE = 'storage_orphan_scan';

    private function __construct(private readonly BinaryCleanup $cleanup, private readonly Closure $log) {}

    public static function schedule(BinaryCleanup $cleanup, bool $enabled, Closure $log): ScheduledJob
    {
        $inventory = new self($cleanup, $log);
        return new ScheduledJob(
            self::CODE,
            SchedulerConfig::integer('STORAGE_ORPHAN_SCAN_INTERVAL_SECONDS', 60, 60, 86400),
            $enabled && SchedulerConfig::enabled('STORAGE_ORPHAN_SCAN_ENABLED', false),
            SchedulerConfig::integer('STORAGE_ORPHAN_SCAN_BATCH_LIMIT', 100, 1, 1000),
            $inventory->advance(...),
        );
    }

    private function advance(int $limit): int
    {
        try {
            if ($this->scan === null) {
                $this->scan = $this->cleanup->orphanCounts($limit);
                $this->total = $this->pages = 0;
            } else {
                $this->scan->next();
            }
            $count = $this->scan->current();
            if ($count !== null) {
                $this->total += $count;
                ++$this->pages;
            } else {
                $this->scan = null;
            }
            ($this->log)(json_encode([
                'jobCode' => self::CODE,
                'pages' => $this->pages,
                'orphans' => $this->total,
                'complete' => $this->scan === null,
            ], JSON_THROW_ON_ERROR));
            return $this->total;
        } catch (Throwable $error) {
            $this->scan = null;
            throw $error;
        }
    }
}
