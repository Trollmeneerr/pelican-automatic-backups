<?php

declare(strict_types=1);

namespace BackupScheduler\Console\Commands;

use BackupScheduler\Models\BackupMigrationSchedule;
use BackupScheduler\Models\BackupScheduleRun;
use BackupScheduler\Services\BackupMigrationService;
use Illuminate\Console\Command;
use Throwable;

class SyncCustomBackupCommand extends Command
{
    protected $signature = 'backup-scheduler:run
        {schedule : The schedule ID or name}
        {--dry-run : Simulate without uploading or deleting}
        {--run= : Internal: ID of the backup_schedule_runs row to report progress to}';

    protected $description = 'Execute a specific backup migration schedule.';

    public function handle(BackupMigrationService $service): int
    {
        $identifier = (string) $this->argument('schedule');
        $dryRun = (bool) $this->option('dry-run');

        $schedule = BackupMigrationSchedule::query()
            ->when(
                ctype_digit($identifier),
                fn ($query) => $query->whereKey((int) $identifier),
                fn ($query) => $query->where('name', $identifier),
            )
            ->first();

        $run = null;
        $runId = $this->option('run');
        if (is_string($runId) && ctype_digit($runId)) {
            $run = BackupScheduleRun::query()->find((int) $runId);
        }

        if (!$schedule instanceof BackupMigrationSchedule) {
            $message = "Backup migration schedule not found: {$identifier}";
            $run?->forceFill(['status' => 'failed', 'stage' => 'Failed', 'message' => $message, 'finished_at' => now()])->save();
            $this->error($message);

            return self::FAILURE;
        }

        // Long backups must not be cut off by the CLI time limit.
        @set_time_limit(0);

        $startedAt = now()->toDateTimeString();
        $this->line("[{$startedAt}] Starting schedule #{$schedule->id} ({$schedule->name})" . ($run ? " run #{$run->id}" : '') . ($dryRun ? ' [dry run]' : ''));

        try {
            $result = $service->executeSchedule($schedule, $dryRun, $run);
        } catch (Throwable $e) {
            $service->recordFailure($schedule, $e, $dryRun, $run);
            $this->error('[' . now()->toDateTimeString() . "] #{$schedule->id} failed: {$e->getMessage()}");

            return self::FAILURE;
        } finally {
            // Safety net: never leave a run row looking active once this process is done.
            if ($run instanceof BackupScheduleRun) {
                $run->refresh();
                if ($run->isActive()) {
                    $run->forceFill(['status' => 'failed', 'stage' => 'Failed', 'message' => $run->message ?: 'Run ended without a result.', 'finished_at' => now()])->save();
                }
            }
        }

        $this->info('[' . now()->toDateTimeString() . "] #{$schedule->id} [{$result['status']}] {$result['message']}");

        return $result['status'] === 'failed' ? self::FAILURE : self::SUCCESS;
    }
}
