<?php

declare(strict_types=1);

namespace BackupScheduler\Providers;

use BackupScheduler\Console\Commands\SyncCustomBackupCommand;
use BackupScheduler\Console\Commands\TickBackupSchedulesCommand;
use BackupScheduler\Services\BackgroundRunner;
use BackupScheduler\Services\BackupMigrationService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

class BackupSchedulerServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(BackupMigrationService::class);
        $this->app->singleton(BackgroundRunner::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__ . '/../../database/migrations');
        $this->loadViewsFrom(__DIR__ . '/../../resources/views', 'backup-scheduler');

        if ($this->app->runningInConsole()) {
            $this->commands([
                TickBackupSchedulesCommand::class,
                SyncCustomBackupCommand::class,
            ]);
        }

        $this->app->booted(function (): void {
            $this->app->make(Schedule::class)
                ->command('backup-scheduler:tick')
                ->everyMinute()
                ->withoutOverlapping();
        });
    }
}
