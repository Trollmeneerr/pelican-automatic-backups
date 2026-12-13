<?php

declare(strict_types=1);

namespace BackupScheduler\Filament\Admin\Resources\BackupMigrationScheduleResource\Pages;

use BackupScheduler\Filament\Admin\Resources\BackupMigrationScheduleResource;
use BackupScheduler\Support\LabeledActions;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListBackupMigrationSchedules extends ListRecords
{
    protected static string $resource = BackupMigrationScheduleResource::class;

    protected function getHeaderActions(): array
    {
        return LabeledActions::header([
            CreateAction::make(),
        ]);
    }
}
