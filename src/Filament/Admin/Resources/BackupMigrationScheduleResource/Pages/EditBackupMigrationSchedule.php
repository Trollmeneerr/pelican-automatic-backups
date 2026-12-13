<?php

declare(strict_types=1);

namespace BackupScheduler\Filament\Admin\Resources\BackupMigrationScheduleResource\Pages;

use BackupScheduler\Filament\Admin\Resources\BackupMigrationScheduleResource;
use BackupScheduler\Models\BackupMigrationSchedule;
use BackupScheduler\Support\LabeledActions;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditBackupMigrationSchedule extends EditRecord
{
    protected static string $resource = BackupMigrationScheduleResource::class;

    private bool $savedSuccessfully = false;

    public function saveAndRun(): void
    {
        $this->savedSuccessfully = false;
        $this->save(shouldRedirect: false);

        if (! $this->savedSuccessfully || ! $this->record instanceof BackupMigrationSchedule) {
            return;
        }

        BackupMigrationScheduleResource::startRun($this->record, false);
    }

    protected function afterSave(): void
    {
        $this->savedSuccessfully = true;
    }

    protected function getHeaderActions(): array
    {
        return LabeledActions::header([
            DeleteAction::make(),
        ]);
    }

    protected function getFormActions(): array
    {
        return [
            $this->getSaveFormAction(),
            Action::make('saveAndRun')
                ->label('Save & Run Now')
                ->icon('heroicon-o-play')
                ->color('success')
                ->action('saveAndRun'),
            $this->getCancelFormAction(),
        ];
    }
}
