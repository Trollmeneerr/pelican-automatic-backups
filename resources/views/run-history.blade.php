@php
    use BackupScheduler\Models\BackupScheduleRun;

    /** @var \BackupScheduler\Models\BackupMigrationSchedule $record */
    $runs = $record->runs()->latest('id')->limit(30)->get();
    $hasActive = $runs->contains(fn (BackupScheduleRun $r) => $r->isActive());
@endphp
<div @if ($hasActive) wire:poll.2s @endif style="display: flex; flex-direction: column; gap: .6rem;">
    @forelse ($runs as $run)
        <div style="border: 1px solid rgba(128, 128, 128, .25); border-radius: .6rem; padding: .7rem .85rem; display: flex; flex-direction: column; gap: .4rem;">
            <div style="display: flex; align-items: center; justify-content: space-between; gap: .5rem; flex-wrap: wrap;">
                <div style="display: flex; align-items: center; gap: .45rem;">
                    <x-filament::badge :color="BackupScheduleRun::statusColor($run->status)" size="sm">
                        {{ BackupScheduleRun::statusLabel($run->status) }}
                    </x-filament::badge>
                    @if ($run->dry_run)
                        <x-filament::badge color="gray" size="sm">Dry run</x-filament::badge>
                    @endif
                    <span style="font-size: .75rem; opacity: .7;">#{{ $run->id }} · {{ ucfirst($run->trigger) }}</span>
                </div>
                <span style="font-size: .75rem; opacity: .7;" title="{{ $run->created_at?->toDateTimeString() }}">
                    {{ $run->created_at?->format('M j, H:i') }} · {{ BackupScheduleRun::formatDuration($run->durationSeconds()) }}
                    @if ($run->bytes_total) · {{ BackupScheduleRun::formatBytes($run->bytes_total) }} @endif
                </span>
            </div>
            @if ($run->isActive())
                <span style="font-size: .75rem; font-weight: 600;">{{ $run->stage }}</span>
                @include('backup-scheduler::partials.progress-bar', ['run' => $run, 'compact' => true])
            @elseif ($run->message)
                <div style="font-size: .75rem; opacity: .85; white-space: pre-wrap; word-break: break-word;">{{ \Illuminate\Support\Str::limit($run->message, 600) }}</div>
            @endif
        </div>
    @empty
        <p style="opacity: .7;">No runs recorded yet. Runs started after this update appear here.</p>
    @endforelse
</div>
