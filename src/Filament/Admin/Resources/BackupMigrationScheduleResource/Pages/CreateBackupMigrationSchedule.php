<?php

declare(strict_types=1);

namespace BackupScheduler\Filament\Admin\Resources\BackupMigrationScheduleResource\Pages;

use BackupScheduler\Filament\Admin\Resources\BackupMigrationScheduleResource;
use BackupScheduler\Models\BackupMigrationSchedule;
use Filament\Resources\Pages\CreateRecord;
use Filament\Resources\Pages\CreateRecord\Concerns\HasWizard;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Wizard;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\HtmlString;

class CreateBackupMigrationSchedule extends CreateRecord
{
    use HasWizard {
        getWizardComponent as baseWizardComponent;
    }

    protected static string $resource = BackupMigrationScheduleResource::class;

    public function createAndRun(): void
    {
        $this->create(another: false);

        if (! $this->record instanceof BackupMigrationSchedule || ! $this->record->exists) {
            return;
        }

        BackupMigrationScheduleResource::startRun($this->record, false);
    }

    public function getSteps(): array
    {
        return BackupMigrationScheduleResource::wizardSteps();
    }

    public function getWizardComponent(): Component
    {
        $wizard = $this->baseWizardComponent();

        if ($wizard instanceof Wizard) {
            $wizard->submitAction(new HtmlString(Blade::render(<<<'BLADE'
                <div style="display: flex; gap: .75rem; flex-wrap: wrap;">
                    <x-filament::button type="submit" icon="heroicon-m-check">
                        Create schedule
                    </x-filament::button>
                    <x-filament::button type="button" color="success" icon="heroicon-m-play" wire:click="createAndRun" wire:loading.attr="disabled">
                        Create &amp; run now
                    </x-filament::button>
                </div>
            BLADE)));
        }

        return $wizard;
    }

    protected function hasSkippableSteps(): bool
    {
        // Allow jumping between steps; everything is validated on submit.
        return true;
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('index');
    }
}
