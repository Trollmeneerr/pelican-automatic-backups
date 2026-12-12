<?php

declare(strict_types=1);

namespace BackupScheduler\Services;

use BackupScheduler\Models\BackupMigrationSchedule;
use BackupScheduler\Models\BackupScheduleRun;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Starts a schedule run in a detached `artisan backup-scheduler:run` process so it is not bound
 * to the web request or the queue worker's retry_after window.
 */
class BackgroundRunner
{
    public function start(BackupMigrationSchedule $schedule, bool $dryRun = false, string $trigger = 'manual'): BackupScheduleRun
    {
        $active = $schedule->activeRun();
        if ($active instanceof BackupScheduleRun) {
            throw new RuntimeException("\"{$schedule->name}\" is already running (run #{$active->id}, {$active->stage}).");
        }

        $run = BackupScheduleRun::query()->create([
            'schedule_id' => $schedule->id,
            'trigger' => $trigger,
            'dry_run' => $dryRun,
            'status' => BackupScheduleRun::STATUS_QUEUED,
            'stage' => 'Waiting to start',
        ]);

        $command = [
            self::phpBinary(),
            base_path('artisan'),
            'backup-scheduler:run',
            (string) $schedule->id,
            '--run=' . $run->id,
        ];
        if ($dryRun) {
            $command[] = '--dry-run';
        }

        $log = storage_path('logs/backup-scheduler.log');
        $shell = 'setsid nohup ' . implode(' ', array_map('escapeshellarg', $command))
            . ' >> ' . escapeshellarg($log) . ' 2>&1 < /dev/null & echo $!';

        try {
            $process = Process::fromShellCommandline($shell, base_path());
            $process->setTimeout(15);
            $process->mustRun();

            $pid = (int) trim($process->getOutput());
            if ($pid > 0) {
                // The child also records its own pid when it starts; don't overwrite a later status.
                BackupScheduleRun::query()
                    ->whereKey($run->id)
                    ->whereNull('pid')
                    ->update(['pid' => $pid]);
            }
        } catch (Throwable $e) {
            $run->forceFill([
                'status' => 'failed',
                'stage' => 'Failed to start',
                'message' => 'Could not start background process: ' . $e->getMessage(),
                'finished_at' => now(),
            ])->save();

            throw new RuntimeException('Could not start background backup process: ' . $e->getMessage(), 0, $e);
        }

        return $run->refresh();
    }

    private static function phpBinary(): string
    {
        // Under php-fpm PHP_BINARY points at the fpm binary, which cannot run artisan.
        $candidates = [PHP_BINDIR . '/php', '/usr/local/bin/php', '/usr/bin/php'];
        foreach ($candidates as $candidate) {
            if (is_file($candidate) && is_executable($candidate)) {
                return $candidate;
            }
        }

        return 'php';
    }
}
