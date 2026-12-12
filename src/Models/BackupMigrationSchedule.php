<?php

declare(strict_types=1);

namespace BackupScheduler\Models;

use App\Models\BackupHost;
use App\Models\Server;
use Carbon\Carbon;
use Cron\CronExpression;
use DateTimeInterface;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Throwable;

class BackupMigrationSchedule extends Model
{
    public const MODE_CUSTOM_PATH = 'custom_path';
    public const MODE_SERVER_BACKUP = 'server_backup';

    public const TARGET_DUAL = 'dual';
    public const TARGET_S3_ONLY = 's3_only';
    public const TARGET_LOCAL_ONLY = 'local_only';

    public const S3_SOURCE_HOST = 'host';
    public const S3_SOURCE_CUSTOM = 'custom';

    protected $table = 'backup_migration_schedules';

    protected $hidden = ['custom_s3_secret'];

    protected $fillable = [
        'name',
        'backup_host_id',
        'local_backup_host_id',
        'server_id',
        'mode',
        'target_mode',
        's3_profile_source',
        's3_internal_endpoint',
        'custom_s3_region',
        'custom_s3_key',
        'custom_s3_secret',
        'custom_s3_bucket',
        'custom_s3_endpoint',
        'custom_s3_internal_endpoint',
        'custom_s3_use_path_style',
        'custom_s3_prefix',
        'source_path',
        'included_folders',
        'excluded_patterns',
        'local_destination_path',
        'cron_expression',
        'only_when_online',
        'dry_run',
        'delete_source_after_success',
        'is_active',
        'last_run_at',
        'next_run_at',
        'last_status',
        'last_message',
    ];

    protected function casts(): array
    {
        return [
            'backup_host_id' => 'integer',
            'local_backup_host_id' => 'integer',
            'server_id' => 'integer',
            'included_folders' => 'array',
            'excluded_patterns' => 'array',
            'custom_s3_use_path_style' => 'boolean',
            'only_when_online' => 'boolean',
            'dry_run' => 'boolean',
            'delete_source_after_success' => 'boolean',
            'is_active' => 'boolean',
            'last_run_at' => 'datetime',
            'next_run_at' => 'datetime',
        ];
    }

    /**
     * The custom S3 secret is stored encrypted with the panel's APP_KEY. Values saved by older versions
     * are still plain text; they are read as-is and encrypted the next time the schedule is saved.
     */
    protected function customS3Secret(): Attribute
    {
        return Attribute::make(
            get: static function (?string $value): ?string {
                if ($value === null || $value === '') {
                    return $value;
                }
                try {
                    return Crypt::decryptString($value);
                } catch (DecryptException) {
                    return $value;
                }
            },
            set: static fn (?string $value): ?string => $value === null || $value === '' ? $value : Crypt::encryptString($value),
        );
    }

    protected static function booted(): void
    {
        // Keep next_run_at in step with the cron so the tick (which runs on next_run_at) picks changes up.
        static::saving(function (self $schedule): void {
            $cronChanged = $schedule->isDirty('cron_expression');
            $activated = $schedule->isDirty('is_active') && $schedule->is_active;

            if (($cronChanged || $activated) && self::nextRunAt($schedule->cron_expression) !== null) {
                $schedule->next_run_at = self::nextRunAt($schedule->cron_expression);
            }
        });
    }

    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class, 'server_id');
    }

    public function backupHost(): BelongsTo
    {
        return $this->belongsTo(BackupHost::class, 'backup_host_id');
    }

    public function localBackupHost(): BelongsTo
    {
        return $this->belongsTo(BackupHost::class, 'local_backup_host_id');
    }

    public function runs(): HasMany
    {
        return $this->hasMany(BackupScheduleRun::class, 'schedule_id');
    }

    public function latestRun(): HasOne
    {
        return $this->hasOne(BackupScheduleRun::class, 'schedule_id')->latestOfMany();
    }

    public function activeRun(): ?BackupScheduleRun
    {
        $run = $this->runs()
            ->whereIn('status', BackupScheduleRun::ACTIVE_STATUSES)
            ->latest('id')
            ->first();

        if ($run instanceof BackupScheduleRun && $run->reapIfDead()) {
            return null;
        }

        return $run;
    }

    /**
     * Next N run times for the given cron expression.
     *
     * @return list<Carbon>
     */
    public static function upcomingRuns(?string $expr, int $count = 3): array
    {
        if (!is_string($expr) || trim($expr) === '' || !CronExpression::isValidExpression(trim($expr))) {
            return [];
        }

        try {
            $cron = new CronExpression(trim($expr));
            $runs = [];
            foreach ($cron->getMultipleRunDates($count, now()) as $date) {
                $runs[] = Carbon::instance($date);
            }

            return $runs;
        } catch (Throwable) {
            return [];
        }
    }

    public function isDue(?DateTimeInterface $now = null): bool
    {
        if (!$this->is_active) {
            return false;
        }

        return (new CronExpression($this->cron_expression))->isDue($now ?? now());
    }

    public function computeNextRun(?DateTimeInterface $now = null): Carbon
    {
        $next = (new CronExpression($this->cron_expression))->getNextRunDate($now ?? now());

        return Carbon::instance($next);
    }

    /**
     * @return array<string, string>
     */
    public static function cronPresets(): array
    {
        return [
            '*/15 * * * *' => 'Every 15 minutes',
            '0 * * * *' => 'Hourly',
            '0 */4 * * *' => 'Every 4 hours',
            '0 */6 * * *' => 'Every 6 hours',
            '0 0 * * *' => 'Daily at 00:00',
            '0 3 * * *' => 'Daily at 03:00',
            '0 3 * * 0' => 'Weekly (Sunday 03:00)',
            '0 3 1 * *' => 'Monthly (1st at 03:00)',
            'custom' => 'Custom',
        ];
    }

    public static function matchingPreset(?string $expr): string
    {
        if (!is_string($expr)) {
            return 'custom';
        }

        $normalized = preg_replace('/\s+/', ' ', trim($expr)) ?? '';
        $presets = self::cronPresets();
        unset($presets['custom']);

        return array_key_exists($normalized, $presets) ? $normalized : 'custom';
    }

    public static function nextRunAt(?string $expr, ?DateTimeInterface $now = null): ?Carbon
    {
        if (!is_string($expr)) {
            return null;
        }

        $trimmed = trim($expr);
        if ($trimmed === '' || !CronExpression::isValidExpression($trimmed)) {
            return null;
        }

        try {
            $next = (new CronExpression($trimmed))->getNextRunDate($now ?? now());

            return Carbon::instance($next);
        } catch (Throwable) {
            return null;
        }
    }

    public static function formatScheduleSummary(?string $expr, ?DateTimeInterface $now = null): string
    {
        if (!is_string($expr) || trim($expr) === '') {
            return 'Enter a standard 5-field cron expression (minute hour day month weekday).';
        }

        $trimmed = trim($expr);
        if (!CronExpression::isValidExpression($trimmed)) {
            return 'Invalid cron expression. Expected 5 fields (minute hour day month weekday).';
        }

        $description = self::describeCron($trimmed);
        $next = self::nextRunAt($trimmed, $now);

        if ($next === null) {
            return "Runs: {$description}";
        }

        return "Runs: {$description} (Next: {$next->format('Y-m-d H:i')})";
    }

    public static function describeCron(?string $expr): string
    {
        if (!is_string($expr) || trim($expr) === '') {
            return 'Not set';
        }

        $normalized = preg_replace('/\s+/', ' ', trim($expr)) ?? '';
        if (!CronExpression::isValidExpression($normalized)) {
            return 'Invalid cron expression';
        }

        $macroDescription = match (strtolower($normalized)) {
            '@hourly' => 'Every hour (at :00)',
            '@daily', '@midnight' => 'Daily at 00:00',
            '@weekly' => 'Weekly on Sunday at 00:00',
            '@monthly' => 'Monthly on day 1 at 00:00',
            '@yearly', '@annually' => 'Yearly on Jan 1 at 00:00',
            default => null,
        };

        if ($macroDescription !== null) {
            return $macroDescription;
        }

        $parts = explode(' ', $normalized);
        if (count($parts) !== 5) {
            return $normalized;
        }

        [$minute, $hour, $dayOfMonth, $month, $dayOfWeek] = $parts;

        if ($minute === '*' && $hour === '*' && $dayOfMonth === '*' && $month === '*' && $dayOfWeek === '*') {
            return 'Every minute';
        }

        if (preg_match('/^\*\/(\d+)$/', $minute, $m) === 1 && $hour === '*' && $dayOfMonth === '*' && $month === '*' && $dayOfWeek === '*') {
            $step = (int) $m[1];

            return $step === 1 ? 'Every minute' : "Every {$step} minutes";
        }

        if (ctype_digit($minute) && $hour === '*' && $dayOfMonth === '*' && $month === '*' && $dayOfWeek === '*') {
            $mm = str_pad($minute, 2, '0', STR_PAD_LEFT);

            return "Every hour (at :{$mm})";
        }

        if (ctype_digit($minute) && preg_match('/^\*\/(\d+)$/', $hour, $m) === 1 && $dayOfMonth === '*' && $month === '*' && $dayOfWeek === '*') {
            $step = (int) $m[1];
            $mm = str_pad($minute, 2, '0', STR_PAD_LEFT);

            if ($step === 1) {
                return "Every hour (at :{$mm})";
            }

            return $mm === '00' ? "Every {$step} hours" : "Every {$step} hours (at :{$mm})";
        }

        if (ctype_digit($minute) && ctype_digit($hour)) {
            $time = sprintf('%02d:%02d', (int) $hour, (int) $minute);

            if ($dayOfMonth === '*' && $month === '*' && $dayOfWeek === '*') {
                return "Daily at {$time}";
            }

            if (preg_match('/^\*\/(\d+)$/', $dayOfMonth, $m) === 1 && $month === '*' && $dayOfWeek === '*') {
                $step = (int) $m[1];

                return $step === 1 ? "Daily at {$time}" : "Every {$step} days at {$time}";
            }

            if ($dayOfMonth === '*' && $month === '*' && $dayOfWeek !== '*') {
                return 'Weekly on ' . self::formatDayOfWeek($dayOfWeek) . " at {$time}";
            }

            if ($dayOfMonth !== '*' && $month === '*' && $dayOfWeek === '*') {
                return "Monthly on day {$dayOfMonth} at {$time}";
            }

            if ($dayOfMonth !== '*' && $month !== '*' && $dayOfWeek === '*') {
                return 'Yearly on ' . self::formatMonth($month) . " {$dayOfMonth} at {$time}";
            }
        }

        return self::describeGenericCron($minute, $hour, $dayOfMonth, $month, $dayOfWeek);
    }

    private static function describeGenericCron(
        string $minute,
        string $hour,
        string $dayOfMonth,
        string $month,
        string $dayOfWeek
    ): string {
        $segments = [];

        if (ctype_digit($minute) && ctype_digit($hour)) {
            $segments[] = 'at ' . sprintf('%02d:%02d', (int) $hour, (int) $minute);
        } else {
            if ($minute === '*') {
                $segments[] = 'every minute';
            } elseif (preg_match('/^\*\/(\d+)$/', $minute, $m) === 1) {
                $step = (int) $m[1];
                $segments[] = $step === 1 ? 'every minute' : "every {$step} minutes";
            } elseif (ctype_digit($minute)) {
                $segments[] = 'at minute ' . str_pad($minute, 2, '0', STR_PAD_LEFT);
            } else {
                $segments[] = "at minutes {$minute}";
            }

            if ($hour === '*') {
                if ($minute !== '*' && !str_starts_with($minute, '*/')) {
                    $segments[] = 'every hour';
                }
            } elseif (preg_match('/^\*\/(\d+)$/', $hour, $m) === 1) {
                $step = (int) $m[1];
                $segments[] = $step === 1 ? 'every hour' : "every {$step} hours";
            } elseif (ctype_digit($hour)) {
                $segments[] = 'during hour ' . str_pad($hour, 2, '0', STR_PAD_LEFT);
            } else {
                $segments[] = "during hours {$hour}";
            }
        }

        if ($dayOfMonth !== '*') {
            if (preg_match('/^\*\/(\d+)$/', $dayOfMonth, $m) === 1) {
                $step = (int) $m[1];
                $segments[] = $step === 1 ? 'every day' : "every {$step} days";
            } else {
                $segments[] = "on day {$dayOfMonth}";
            }
        }

        if ($month !== '*') {
            $segments[] = 'in ' . self::formatMonth($month);
        }

        if ($dayOfWeek !== '*') {
            $segments[] = 'on ' . self::formatDayOfWeek($dayOfWeek);
        }

        return ucfirst(implode(', ', $segments));
    }

    private static function formatDayOfWeek(string $expr): string
    {
        $days = [
            '0' => 'Sunday',
            '1' => 'Monday',
            '2' => 'Tuesday',
            '3' => 'Wednesday',
            '4' => 'Thursday',
            '5' => 'Friday',
            '6' => 'Saturday',
            '7' => 'Sunday',
            'SUN' => 'Sunday',
            'MON' => 'Monday',
            'TUE' => 'Tuesday',
            'WED' => 'Wednesday',
            'THU' => 'Thursday',
            'FRI' => 'Friday',
            'SAT' => 'Saturday',
        ];

        $upper = strtoupper($expr);
        if (isset($days[$upper])) {
            return $days[$upper];
        }

        if ($upper === '1-5' || $upper === 'MON-FRI') {
            return 'weekdays (Mon–Fri)';
        }

        if ($upper === '0,6' || $upper === '6,0' || $upper === 'SAT,SUN' || $upper === 'SUN,SAT') {
            return 'weekends';
        }

        $parts = explode(',', $upper);
        $mapped = array_map(static function (string $part) use ($days): string {
            if (isset($days[$part])) {
                return $days[$part];
            }

            if (str_contains($part, '-')) {
                [$start, $end] = explode('-', $part, 2);
                if (isset($days[$start], $days[$end])) {
                    return "{$days[$start]}–{$days[$end]}";
                }
            }

            return $part;
        }, $parts);

        return implode(', ', $mapped);
    }

    private static function formatMonth(string $expr): string
    {
        $months = [
            '1' => 'Jan',
            '2' => 'Feb',
            '3' => 'Mar',
            '4' => 'Apr',
            '5' => 'May',
            '6' => 'Jun',
            '7' => 'Jul',
            '8' => 'Aug',
            '9' => 'Sep',
            '10' => 'Oct',
            '11' => 'Nov',
            '12' => 'Dec',
            'JAN' => 'Jan',
            'FEB' => 'Feb',
            'MAR' => 'Mar',
            'APR' => 'Apr',
            'MAY' => 'May',
            'JUN' => 'Jun',
            'JUL' => 'Jul',
            'AUG' => 'Aug',
            'SEP' => 'Sep',
            'OCT' => 'Oct',
            'NOV' => 'Nov',
            'DEC' => 'Dec',
        ];

        $upper = strtoupper($expr);
        if (isset($months[$upper])) {
            return $months[$upper];
        }

        $parts = explode(',', $upper);
        $mapped = array_map(static fn (string $part): string => $months[$part] ?? $part, $parts);

        return implode(', ', $mapped);
    }

    /**
     * @return list<string>
     */
    public function normalizedIncludedFolders(): array
    {
        $raw = $this->included_folders;
        if (!is_array($raw)) {
            return [];
        }

        $folders = [];
        foreach ($raw as $item) {
            if (!is_string($item)) {
                continue;
            }

            $trimmed = trim($item);
            if ($trimmed === '') {
                continue;
            }

            $isAbsolute = str_starts_with($trimmed, '/');
            $trimmed = trim($trimmed, '/');
            if ($trimmed === '' || $trimmed === '.' || $trimmed === '..' || str_contains($trimmed, '..')) {
                continue;
            }

            $folders[] = $isAbsolute ? '/' . $trimmed : $trimmed;
        }

        return array_values(array_unique($folders));
    }

    /**
     * @return list<string>
     */
    public function normalizedExcludedPatterns(): array
    {
        $raw = $this->excluded_patterns;
        if (!is_array($raw)) {
            return [];
        }

        $patterns = [];
        foreach ($raw as $item) {
            if (!is_string($item)) {
                continue;
            }

            $trimmed = trim($item);
            if ($trimmed !== '') {
                $patterns[] = $trimmed;
            }
        }

        return array_values(array_unique($patterns));
    }
}
