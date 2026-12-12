<?php

declare(strict_types=1);

namespace BackupScheduler;

use BackupScheduler\Filament\Admin\Resources\BackupMigrationScheduleResource;
use Filament\Contracts\Plugin;
use Filament\Panel;

class BackupSchedulerPlugin implements Plugin
{
    public function getId(): string
    {
        return 'backup-scheduler';
    }

    public function register(Panel $panel): void
    {
        $panel->resources([
            BackupMigrationScheduleResource::class,
        ]);
    }

    public function boot(Panel $panel): void
    {
    }

    public static function make(): static
    {
        return app(static::class);
    }

    public static function get(): static
    {
        /** @var static */
        return filament(app(static::class)->getId());
    }
}
