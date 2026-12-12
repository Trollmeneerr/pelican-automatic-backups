<?php

declare(strict_types=1);

namespace BackupScheduler\Services;

use BackupScheduler\Models\BackupScheduleRun;
use Throwable;

/**
 * Writes the progress of one backup run to its `backup_schedule_runs` row.
 * Without a run every call is a no-op, so the service can report unconditionally.
 */
class RunProgress
{
    private const WRITE_INTERVAL_SECONDS = 1.0;

    private float $lastWrite = 0.0;

    private int $rangeStart = 0;

    private int $rangeEnd = 100;

    public function __construct(private readonly ?BackupScheduleRun $run = null)
    {
    }

    public function run(): ?BackupScheduleRun
    {
        return $this->run;
    }

    public function start(): void
    {
        $this->write([
            'status' => BackupScheduleRun::STATUS_RUNNING,
            'stage' => 'Starting',
            'pid' => getmypid() ?: null,
            'started_at' => now(),
        ], force: true);
    }

    /**
     * Enter a new stage. A null percentage shows an indeterminate bar.
     */
    public function stage(string $stage, ?int $percent = null): void
    {
        $this->write([
            'stage' => mb_substr($stage, 0, 128),
            'progress' => $percent === null ? null : max(0, min(100, $percent)),
            'bytes_done' => null,
            'bytes_total' => null,
        ], force: true);
    }

    /**
     * Map the byte counts of the following transfer onto the overall [start, end] percentage window.
     */
    public function range(int $start, int $end): void
    {
        $this->rangeStart = max(0, min(100, $start));
        $this->rangeEnd = max($this->rangeStart, min(100, $end));
    }

    public function bytes(int $done, int $total): void
    {
        $percent = $total > 0
            ? $this->rangeStart + (int) floor(($this->rangeEnd - $this->rangeStart) * min($done, $total) / $total)
            : null;

        $this->write([
            'progress' => $percent,
            'bytes_done' => $done,
            'bytes_total' => $total > 0 ? $total : null,
        ], force: $total > 0 && $done >= $total);
    }

    public function finish(string $status, string $message): void
    {
        $data = [
            'status' => $status,
            'stage' => match ($status) {
                'success' => 'Completed',
                'dry_run' => 'Dry run complete',
                'skipped' => 'Skipped',
                default => 'Failed',
            },
            'message' => $message,
            'finished_at' => now(),
        ];

        if (in_array($status, ['success', 'dry_run'], true)) {
            $data['progress'] = 100;
        }

        $this->write($data, force: true);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function write(array $data, bool $force = false): void
    {
        if (!$this->run instanceof BackupScheduleRun) {
            return;
        }

        $now = microtime(true);
        if (!$force && ($now - $this->lastWrite) < self::WRITE_INTERVAL_SECONDS) {
            return;
        }

        $this->lastWrite = $now;

        try {
            $this->run->forceFill($data)->save();
        } catch (Throwable) {
            // Progress reporting must never break the backup itself.
        }
    }
}
