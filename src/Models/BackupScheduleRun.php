<?php

declare(strict_types=1);

namespace BackupScheduler\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BackupScheduleRun extends Model
{
    public const STATUS_QUEUED = 'queued';
    public const STATUS_RUNNING = 'running';

    public const ACTIVE_STATUSES = [self::STATUS_QUEUED, self::STATUS_RUNNING];

    protected $table = 'backup_schedule_runs';

    protected $fillable = [
        'schedule_id',
        'trigger',
        'dry_run',
        'status',
        'stage',
        'progress',
        'bytes_done',
        'bytes_total',
        'message',
        'pid',
        'started_at',
        'finished_at',
    ];

    protected function casts(): array
    {
        return [
            'schedule_id' => 'integer',
            'dry_run' => 'boolean',
            'progress' => 'integer',
            'bytes_done' => 'integer',
            'bytes_total' => 'integer',
            'pid' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(BackupMigrationSchedule::class, 'schedule_id');
    }

    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE_STATUSES, true);
    }

    /**
     * Whether the OS process that owns this run still exists. Runs without a pid
     * (not yet launched) count as alive for a short grace period.
     */
    public function processAlive(): bool
    {
        if ($this->pid === null || $this->pid <= 0) {
            return $this->created_at !== null && $this->created_at->gt(now()->subMinute());
        }

        $stat = @file_get_contents("/proc/{$this->pid}/stat");
        if (is_string($stat)) {
            // Zombie processes still answer kill(0); treat them as dead.
            return preg_match('/\)\s+Z\s/', $stat) !== 1;
        }

        if (function_exists('posix_kill')) {
            return @posix_kill($this->pid, 0);
        }

        return false;
    }

    /**
     * Mark an active run as failed when its process has disappeared (e.g. a PHP fatal or container restart).
     */
    public function reapIfDead(): bool
    {
        if (!$this->isActive() || $this->processAlive()) {
            return false;
        }

        $this->forceFill([
            'status' => 'failed',
            'stage' => 'Process died',
            'message' => trim(($this->message ? $this->message . "\n" : '') . 'Backup process exited unexpectedly (crash, out of memory or restart).'),
            'finished_at' => now(),
        ])->save();

        $schedule = $this->schedule;
        if ($schedule instanceof BackupMigrationSchedule && !$this->dry_run) {
            $schedule->forceFill([
                'last_run_at' => $this->started_at ?? $this->created_at,
                'last_status' => 'failed',
                'last_message' => 'Backup process exited unexpectedly (crash, out of memory or restart).',
            ])->save();
        }

        return true;
    }

    public static function statusColor(?string $status): string
    {
        return match ($status) {
            'success' => 'success',
            'dry_run', 'running', 'queued' => 'info',
            'skipped' => 'warning',
            'failed' => 'danger',
            default => 'gray',
        };
    }

    public static function statusLabel(?string $status): string
    {
        return match ($status) {
            null, '' => 'Never run',
            'dry_run' => 'Dry run',
            default => ucfirst($status),
        };
    }

    public function durationSeconds(): ?int
    {
        if ($this->started_at === null) {
            return null;
        }

        return (int) $this->started_at->diffInSeconds($this->finished_at ?? now(), true);
    }

    public static function formatBytes(?int $bytes): string
    {
        if ($bytes === null) {
            return '—';
        }

        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $value = (float) $bytes;
        $i = 0;
        while ($value >= 1024 && $i < count($units) - 1) {
            $value /= 1024;
            $i++;
        }

        return ($i === 0 ? (string) (int) $value : number_format($value, 1)) . ' ' . $units[$i];
    }

    public static function formatDuration(?int $seconds): string
    {
        if ($seconds === null) {
            return '—';
        }

        if ($seconds < 60) {
            return "{$seconds}s";
        }

        $m = intdiv($seconds, 60);
        $s = $seconds % 60;
        if ($m < 60) {
            return "{$m}m {$s}s";
        }

        return intdiv($m, 60) . 'h ' . ($m % 60) . 'm';
    }
}
