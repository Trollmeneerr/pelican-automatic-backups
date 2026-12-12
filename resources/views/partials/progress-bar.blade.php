@php
    /** @var \BackupScheduler\Models\BackupScheduleRun $run */
    $active = $run->isActive();
    $pct = $run->progress;
    $indeterminate = $active && $pct === null;
    $color = match ($run->status) {
        'success', 'dry_run' => 'var(--success-500, #22c55e)',
        'failed' => 'var(--danger-500, #ef4444)',
        'skipped' => 'var(--warning-500, #f59e0b)',
        default => 'var(--primary-500, #3b82f6)',
    };
    $height = ($compact ?? false) ? '6px' : '10px';
@endphp
<style>
    @keyframes bs-indeterminate { 0% { left: -35%; } 100% { left: 100%; } }
    @keyframes bs-stripes { from { background-position: 1rem 0; } to { background-position: 0 0; } }
</style>
<div style="position: relative; width: 100%; min-width: 8rem; height: {{ $height }}; border-radius: 9999px; overflow: hidden; background: rgba(128, 128, 128, 0.22);"
     role="progressbar" aria-valuemin="0" aria-valuemax="100" @if (! $indeterminate) aria-valuenow="{{ (int) $pct }}" @endif>
    @if ($indeterminate)
        <div style="position: absolute; top: 0; bottom: 0; width: 35%; border-radius: 9999px; background: {{ $color }}; animation: bs-indeterminate 1.4s ease-in-out infinite;"></div>
    @else
        <div style="height: 100%; width: {{ max(2, min(100, (int) ($pct ?? 0))) }}%; border-radius: 9999px; background-color: {{ $color }}; transition: width .6s ease;
            @if ($active) background-image: linear-gradient(45deg, rgba(255,255,255,.18) 25%, transparent 25%, transparent 50%, rgba(255,255,255,.18) 50%, rgba(255,255,255,.18) 75%, transparent 75%, transparent); background-size: 1rem 1rem; animation: bs-stripes 1s linear infinite; @endif"></div>
    @endif
</div>
