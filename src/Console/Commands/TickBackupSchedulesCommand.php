<?php

declare(strict_types=1);

namespace BackupScheduler\Console\Commands;

use BackupScheduler\Models\BackupMigrationSchedule;
use BackupScheduler\Models\BackupScheduleRun;
use BackupScheduler\Services\BackgroundRunner;
use BackupScheduler\Services\BackupMigrationService;
use Illuminate\Console\Command;
use Throwable;

class TickBackupSchedulesCommand extends Command
{
    protected $signature = 'backup-scheduler:tick';

    protected $description = 'Start all due backup migration schedules in the background.';

    public function handle(BackgroundRunner $runner): int
    {
        // Mark runs whose process died (fatal error, container restart) as failed.
        BackupScheduleRun::query()
            ->whereIn('status', BackupScheduleRun::ACTIVE_STATUSES)
            ->get()
            ->each(fn (BackupScheduleRun $run) => $run->reapIfDead()
                ? $this->warn("Run #{$run->id} (schedule #{$run->schedule_id}) died; marked failed.")
                : null);

        foreach (BackupMigrationService::cleanupStaleTempFiles() as $file) {
            $this->line("Removed stale temp file {$file}");
        }

        $schedules = BackupMigrationSchedule::query()
            ->where('is_active', true)
            ->get();

        $hasFailure = false;
        $now = now();

        foreach ($schedules as $schedule) {
            try {
                if ($schedule->next_run_at === null) {
                    // First tick after creation/upgrade: if the cron matches this minute run now, else wait.
                    if (!$schedule->isDue($now)) {
                        $schedule->forceFill(['next_run_at' => $schedule->computeNextRun($now)])->saveQuietly();
                        continue;
                    }
                } elseif ($schedule->next_run_at->gt($now)) {
                    continue;
                }

                // Advance first so a slow or failing start can never fire twice for the same slot.
                $schedule->forceFill(['next_run_at' => $schedule->computeNextRun($now)])->saveQuietly();

                if ($schedule->activeRun() instanceof BackupScheduleRun) {
                    $this->warn("[{$schedule->id}] {$schedule->name}: previous run still in progress; skipping this slot.");
                    continue;
                }

                $run = $runner->start($schedule, false, 'scheduled');
                $this->line("[{$schedule->id}] {$schedule->name}: started run #{$run->id}");
            } catch (Throwable $e) {
                $hasFailure = true;
                $schedule->forceFill([
                    'last_run_at' => now(),
                    'last_status' => 'failed',
                    'last_message' => $e->getMessage(),
                ])->saveQuietly();

                $this->error("[{$schedule->id}] {$schedule->name}: {$e->getMessage()}");
            }
        }

        return $hasFailure ? self::FAILURE : self::SUCCESS;
    }
}
