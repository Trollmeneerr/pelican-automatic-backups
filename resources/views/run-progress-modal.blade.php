@php
    use BackupScheduler\Models\BackupScheduleRun;

    /** @var \BackupScheduler\Models\BackupMigrationSchedule $record */
    $run = $record->runs()->latest('id')->first();
    if ($run instanceof BackupScheduleRun) {
        $run->reapIfDead();
    }
    $active = $run instanceof BackupScheduleRun && $run->isActive();
@endphp
<div @if ($active) wire:poll.1s @endif style="display: flex; flex-direction: column; gap: 1rem;">
    @if (! $run)
        <p style="opacity: .7;">This schedule has not been run yet.</p>
    @else
        <div style="display: flex; align-items: center; justify-content: space-between; gap: .75rem;">
            <div style="display: flex; align-items: center; gap: .5rem;">
                <x-filament::badge :color="BackupScheduleRun::statusColor($run->status)">
                    {{ BackupScheduleRun::statusLabel($run->status) }}
                </x-filament::badge>
                @if ($run->dry_run)
                    <x-filament::badge color="gray">Dry run</x-filament::badge>
                @endif
                <span style="font-size: .8rem; opacity: .7;">Run #{{ $run->id }} · {{ ucfirst($run->trigger) }}</span>
            </div>
            <span style="font-size: .8rem; opacity: .7;">
                {{ BackupScheduleRun::formatDuration($run->durationSeconds()) }}
            </span>
        </div>

        <div style="display: flex; flex-direction: column; gap: .4rem;">
            <div style="display: flex; justify-content: space-between; font-size: .875rem;">
                <span style="font-weight: 600;">{{ $run->stage ?? 'Waiting' }}</span>
                <span style="opacity: .75;">{{ $run->progress !== null ? $run->progress . '%' : '' }}</span>
            </div>
            @include('backup-scheduler::partials.progress-bar', ['run' => $run, 'compact' => false])
            @if ($run->bytes_total)
                <span style="font-size: .75rem; opacity: .7;">
                    {{ BackupScheduleRun::formatBytes($run->bytes_done) }} of {{ BackupScheduleRun::formatBytes($run->bytes_total) }}
                </span>
            @endif
        </div>

        @if ($run->message)
            <div style="font-size: .8rem; padding: .75rem; border-radius: .5rem; background: rgba(128, 128, 128, .12); white-space: pre-wrap; word-break: break-word; max-height: 14rem; overflow-y: auto;">{{ $run->message }}</div>
        @endif

        @if ($active)
            <p style="font-size: .75rem; opacity: .6;">The backup keeps running on the server if you close this window.</p>
        @endif
    @endif
</div>
