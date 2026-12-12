@php
    use BackupScheduler\Models\BackupScheduleRun;

    /** @var \BackupScheduler\Models\BackupMigrationSchedule $record */
    $record = $getRecord();
    $run = $record->latestRun;
    if ($run instanceof BackupScheduleRun && $run->isActive() && $run->reapIfDead()) {
        $record->refresh();
    }
    $active = $run instanceof BackupScheduleRun && $run->isActive();
@endphp
<div style="display: flex; flex-direction: column; gap: .3rem; padding: .25rem .75rem; min-width: 12rem;">
    @if ($active)
        <div style="display: flex; justify-content: space-between; gap: .5rem; font-size: .75rem; line-height: 1rem;">
            <span style="font-weight: 600;">{{ $run->dry_run ? 'Dry run: ' : '' }}{{ $run->stage ?? 'Running' }}</span>
            <span style="opacity: .7; white-space: nowrap;">{{ $run->progress !== null ? $run->progress . '%' : '' }}</span>
        </div>
        @include('backup-scheduler::partials.progress-bar', ['run' => $run, 'compact' => true])
        @if ($run->bytes_total)
            <span style="font-size: .7rem; opacity: .7;">
                {{ BackupScheduleRun::formatBytes($run->bytes_done) }} / {{ BackupScheduleRun::formatBytes($run->bytes_total) }}
            </span>
        @endif
    @else
        <div style="display: flex; align-items: center; gap: .5rem;">
            <x-filament::badge :color="BackupScheduleRun::statusColor($record->last_status)">
                {{ BackupScheduleRun::statusLabel($record->last_status) }}
            </x-filament::badge>
            @if ($record->last_run_at)
                <span style="font-size: .75rem; opacity: .7;">{{ $record->last_run_at->diffForHumans() }}</span>
            @endif
        </div>
    @endif
</div>
