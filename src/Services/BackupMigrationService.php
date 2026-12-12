<?php

declare(strict_types=1);

namespace BackupScheduler\Services;

use App\Extensions\BackupAdapter\BackupAdapterService;
use App\Extensions\BackupAdapter\Schemas\S3BackupSchema;
use App\Extensions\BackupAdapter\Schemas\WingsBackupSchema;
use App\Models\Backup;
use App\Models\BackupHost;
use App\Models\Server;
use App\Models\User;
use App\Repositories\Daemon\DaemonFileRepository;
use App\Repositories\Daemon\DaemonServerRepository;
use App\Services\Backups\DeleteBackupService;
use App\Services\Backups\ServerConfigExporterService;
use Aws\S3\S3Client;
use BackupScheduler\Models\BackupMigrationSchedule;
use BackupScheduler\Models\BackupScheduleRun;
use GuzzleHttp\Psr7\LimitStream;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

class BackupMigrationService
{
    private const MULTIPART_THRESHOLD_BYTES = 100 * 1024 * 1024; // 100 MiB
    // Parts are streamed from disk, never buffered as strings, so memory stays flat regardless of size.
    private const MULTIPART_PART_BYTES = 16 * 1024 * 1024; // 16 MiB
    private const WINGS_LIST_TIMEOUT_SECONDS = 120;
    private const WINGS_LIST_ATTEMPTS = 3;
    public const TEMP_FILE_PREFIX = 'backup-scheduler-';
    /** Local copies this plugin writes are named "<uuid>-<name>"; retention only ever prunes files like that. */
    private const LOCAL_BACKUP_NAME_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}-/i';

    private RunProgress $progress;

    /** Whether results are written to the schedule (false for manual dry runs). */
    private bool $persistResult = true;

    /** @var array<string, true> */
    private static array $tempFiles = [];

    private static bool $shutdownRegistered = false;

    public function __construct(
        private readonly DaemonServerRepository $daemonServerRepository,
        private readonly DaemonFileRepository $daemonFileRepository,
        private readonly BackupAdapterService $backupAdapterService,
        private readonly ServerConfigExporterService $configExporterService,
        private readonly DeleteBackupService $deleteBackupService,
    ) {
        $this->progress = new RunProgress();
    }

    /**
     * Execute a backup migration schedule.
     *
     * @return array{status: string, message: string, uuid?: string, key?: string, bytes?: int, local_path?: string}
     */
    public function executeSchedule(BackupMigrationSchedule $schedule, bool $dryRun = false, ?BackupScheduleRun $run = null): array
    {
        $this->progress = new RunProgress($run);
        $this->persistResult = !$dryRun;
        $this->progress->start();

        $effectiveDryRun = $dryRun || $schedule->dry_run;
        $server = $schedule->server_id ? Server::query()->find($schedule->server_id) : null;

        if ($schedule->only_when_online) {
            $this->progress->stage('Checking server status');

            if (!$server instanceof Server) {
                return $this->recordResult($schedule, 'skipped', 'Server is required when only_when_online is enabled.', $effectiveDryRun);
            }

            if (!$this->isServerOnline($server)) {
                return $this->recordResult($schedule, 'skipped', "Server {$server->uuid} is offline; skipping.", $effectiveDryRun);
            }
        }

        $mode = $schedule->mode ?: BackupMigrationSchedule::MODE_CUSTOM_PATH;
        $targetMode = $schedule->target_mode ?: BackupMigrationSchedule::TARGET_DUAL;
        $needsS3 = in_array($targetMode, [BackupMigrationSchedule::TARGET_DUAL, BackupMigrationSchedule::TARGET_S3_ONLY], true);
        $needsLocal = in_array($targetMode, [BackupMigrationSchedule::TARGET_DUAL, BackupMigrationSchedule::TARGET_LOCAL_ONLY], true);

        if ($mode === BackupMigrationSchedule::MODE_SERVER_BACKUP) {
            return $this->executeServerBackup($schedule, $server, $needsS3, $needsLocal, $effectiveDryRun);
        }

        return $this->executeCustomPathBackup($schedule, $server, $needsS3, $needsLocal, $effectiveDryRun);
    }

    /**
     * @return array{status: string, message: string, uuid?: string, key?: string, bytes?: int, local_path?: string}
     */
    private function executeCustomPathBackup(
        BackupMigrationSchedule $schedule,
        ?Server $server,
        bool $needsS3,
        bool $needsLocal,
        bool $effectiveDryRun,
    ): array {
        $includedFolders = $schedule->normalizedIncludedFolders();
        $excludedPatterns = $schedule->normalizedExcludedPatterns();
        $sourcePath = trim((string) $schedule->source_path);

        if ($includedFolders !== []) {
            return $this->executeCustomFoldersBackup(
                $schedule,
                $server,
                $sourcePath,
                $includedFolders,
                $excludedPatterns,
                $needsS3,
                $needsLocal,
                $effectiveDryRun
            );
        }

        if ($sourcePath === '' || !is_file($sourcePath) || !is_readable($sourcePath)) {
            return $this->recordResult($schedule, 'failed', "Source file does not exist or is not readable: {$sourcePath}", $effectiveDryRun);
        }

        $bytes = filesize($sourcePath);
        if ($bytes === false) {
            return $this->recordResult($schedule, 'failed', "Failed to determine file size for: {$sourcePath}", $effectiveDryRun);
        }

        $this->progress->stage('Checksumming source file');
        $sha256 = hash_file('sha256', $sourcePath);
        if ($sha256 === false) {
            return $this->recordResult($schedule, 'failed', "Failed to compute SHA-256 checksum for: {$sourcePath}", $effectiveDryRun);
        }

        $backupUuid = Str::uuid()->toString();
        $serverSegment = $server?->uuid ?: 'global';

        $s3Config = $needsS3 ? $this->resolveS3Config($schedule) : null;
        $s3Key = $s3Config !== null ? $this->buildS3Key($s3Config['prefix'], $serverSegment, $backupUuid) : null;
        $localTarget = $needsLocal ? $this->resolveLocalDestinationPath($schedule, $sourcePath, $backupUuid) : null;

        if ($effectiveDryRun) {
            $actions = [];
            if ($s3Config !== null && $s3Key !== null) {
                $endpointNote = $s3Config['panel_endpoint'] ? " via {$s3Config['panel_endpoint']}" : '';
                $actions[] = "upload {$bytes} bytes to s3://{$s3Config['bucket']}/{$s3Key}{$endpointNote}";
            }
            if ($localTarget !== null) {
                $actions[] = "copy {$bytes} bytes to {$localTarget}";
            }

            $pruneNote = $this->buildCustomPathDryRunPruneNote($schedule, $s3Config, $localTarget);

            return $this->recordResult(
                $schedule,
                'dry_run',
                'Dry run: would ' . implode(' and ', $actions) . $pruneNote,
                true,
                array_filter([
                    'uuid' => $backupUuid,
                    'key' => $s3Key,
                    'bytes' => $bytes,
                    'local_path' => $localTarget,
                ], static fn ($v): bool => $v !== null)
            );
        }

        $messages = $this->deliverArchiveToTargets(
            $schedule,
            $server,
            $serverSegment,
            $backupUuid,
            $sourcePath,
            $bytes,
            $sha256,
            $s3Config,
            $s3Key,
            $localTarget
        );

        if ($schedule->delete_source_after_success && !unlink($sourcePath)) {
            throw new RuntimeException("Backup targets succeeded, but failed to delete source file: {$sourcePath}");
        }

        return $this->recordResult(
            $schedule,
            'success',
            implode('; ', $messages),
            false,
            array_filter([
                'uuid' => $backupUuid,
                'key' => $s3Key,
                'bytes' => $bytes,
                'local_path' => $localTarget,
            ], static fn ($v): bool => $v !== null)
        );
    }

    /**
     * Archive only the selected folders into a temporary .tar.gz and deliver it to enabled targets.
     *
     * @param list<string> $includedFolders
     * @param list<string> $excludedPatterns
     * @return array{status: string, message: string, uuid?: string, key?: string, bytes?: int, local_path?: string}
     */
    private function executeCustomFoldersBackup(
        BackupMigrationSchedule $schedule,
        ?Server $server,
        string $sourcePath,
        array $includedFolders,
        array $excludedPatterns,
        bool $needsS3,
        bool $needsLocal,
        bool $effectiveDryRun,
    ): array {
        $baseDir = null;
        if ($sourcePath !== '') {
            if (!is_dir($sourcePath) || !is_readable($sourcePath)) {
                return $this->recordResult(
                    $schedule,
                    'failed',
                    "Source path must be a readable directory when Included Folders are specified: {$sourcePath}",
                    $effectiveDryRun
                );
            }
            $baseDir = rtrim($sourcePath, '/');
        }

        $tarEntries = [];
        foreach ($includedFolders as $folder) {
            if (str_starts_with($folder, '/')) {
                $fullPath = $folder;
                $tarEntries[] = ['chdir' => '/', 'entry' => ltrim($folder, '/')];
            } else {
                if ($baseDir === null) {
                    return $this->recordResult(
                        $schedule,
                        'failed',
                        "Included folder '{$folder}' is relative, but Custom Backup Source Path is empty.",
                        $effectiveDryRun
                    );
                }
                $fullPath = $baseDir . '/' . $folder;
                $tarEntries[] = ['chdir' => $baseDir, 'entry' => $folder];
            }

            if (!file_exists($fullPath) || !is_readable($fullPath)) {
                return $this->recordResult(
                    $schedule,
                    'failed',
                    "Included folder or path does not exist or is not readable: {$fullPath}",
                    $effectiveDryRun
                );
            }
        }

        $backupUuid = Str::uuid()->toString();
        $serverSegment = $server?->uuid ?: 'global';
        $archiveLabel = Str::slug($schedule->name ?: 'backup') . '.tar.gz';

        $s3Config = $needsS3 ? $this->resolveS3Config($schedule) : null;
        $s3Key = $s3Config !== null ? $this->buildS3Key($s3Config['prefix'], $serverSegment, $backupUuid) : null;
        $localTarget = $needsLocal ? $this->resolveLocalDestinationPath($schedule, $archiveLabel, $backupUuid) : null;

        if ($effectiveDryRun) {
            $actions = [];
            if ($s3Config !== null && $s3Key !== null) {
                $endpointNote = $s3Config['panel_endpoint'] ? " via {$s3Config['panel_endpoint']}" : '';
                $actions[] = "upload to s3://{$s3Config['bucket']}/{$s3Key}{$endpointNote}";
            }
            if ($localTarget !== null) {
                $actions[] = "copy to {$localTarget}";
            }

            $folderList = implode(', ', $includedFolders);
            $excludeNote = $excludedPatterns !== [] ? ' (excluding: ' . implode(', ', $excludedPatterns) . ')' : '';
            $pruneNote = $this->buildCustomPathDryRunPruneNote($schedule, $s3Config, $localTarget);

            return $this->recordResult(
                $schedule,
                'dry_run',
                "Dry run: would archive folders [{$folderList}]{$excludeNote} into temporary .tar.gz and " . implode(' and ', $actions) . $pruneNote,
                true,
                array_filter([
                    'uuid' => $backupUuid,
                    'key' => $s3Key,
                    'local_path' => $localTarget,
                ], static fn ($v): bool => $v !== null)
            );
        }

        $tempArchive = rtrim(sys_get_temp_dir(), '/') . '/' . self::TEMP_FILE_PREFIX . $backupUuid . '.tar.gz';
        $this->trackTempFile($tempArchive);

        try {
            $this->progress->stage('Archiving ' . count($includedFolders) . ' folder(s)');
            $this->createTarGzArchive($tempArchive, $tarEntries, $excludedPatterns);

            $bytes = filesize($tempArchive);
            if ($bytes === false) {
                throw new RuntimeException("Failed to determine temporary archive size: {$tempArchive}");
            }

            $sha256 = hash_file('sha256', $tempArchive);
            if ($sha256 === false) {
                throw new RuntimeException("Failed to compute SHA-256 checksum for temporary archive: {$tempArchive}");
            }

            $messages = $this->deliverArchiveToTargets(
                $schedule,
                $server,
                $serverSegment,
                $backupUuid,
                $tempArchive,
                $bytes,
                $sha256,
                $s3Config,
                $s3Key,
                $localTarget
            );

            $folderCount = count($includedFolders);
            array_unshift($messages, "Archived {$folderCount} included folder(s) ({$bytes} bytes)");

            return $this->recordResult(
                $schedule,
                'success',
                implode('; ', $messages),
                false,
                array_filter([
                    'uuid' => $backupUuid,
                    'key' => $s3Key,
                    'bytes' => $bytes,
                    'local_path' => $localTarget,
                ], static fn ($v): bool => $v !== null)
            );
        } finally {
            $this->removeTempFile($tempArchive);
        }
    }

    /**
     * @param list<array{chdir: string, entry: string}> $tarEntries
     * @param list<string> $excludedPatterns
     */
    private function createTarGzArchive(string $archivePath, array $tarEntries, array $excludedPatterns): void
    {
        $command = ['tar', '-czf', $archivePath];

        foreach ($excludedPatterns as $pattern) {
            $command[] = '--exclude=' . $pattern;
        }

        $currentChdir = null;
        foreach ($tarEntries as $item) {
            // A member name starting with "-" would be read by tar as an option (e.g. --to-command).
            if ($item['entry'] === '' || str_starts_with($item['entry'], '-')) {
                throw new RuntimeException("Refusing to archive the path '{$item['entry']}': folder names may not start with '-'.");
            }
            if ($item['chdir'] !== $currentChdir) {
                $command[] = '-C';
                $command[] = $item['chdir'];
                $currentChdir = $item['chdir'];
            }
            $command[] = $item['entry'];
        }

        $process = new Process($command);
        $process->setTimeout(3600);
        $process->run();

        if (!$process->isSuccessful() || !is_file($archivePath)) {
            $errorOutput = trim($process->getErrorOutput() ?: $process->getOutput());
            throw new RuntimeException("Failed to create tar.gz archive: {$errorOutput}");
        }
    }

    /**
     * @param array<string, mixed>|null $s3Config
     * @return list<string>
     */
    private function deliverArchiveToTargets(
        BackupMigrationSchedule $schedule,
        ?Server $server,
        string $serverSegment,
        string $backupUuid,
        string $archivePath,
        int $bytes,
        string $sha256,
        ?array $s3Config,
        ?string $s3Key,
        ?string $localTarget,
    ): array {
        $messages = [];
        $retentionLimit = $this->resolveScheduleRetentionLimit($schedule);

        if ($s3Config !== null && $s3Key !== null) {
            $this->progress->stage('Uploading to S3', 0);
            $this->progress->range(0, $localTarget !== null ? 90 : 100);
            $s3 = $this->createS3Client($s3Config);
            $this->uploadFile($s3, $s3Config['bucket'], $s3Key, $archivePath, $bytes);
            $this->progress->stage('Verifying S3 upload', $localTarget !== null ? 90 : 99);
            $this->verifyUpload($s3, $s3Config['bucket'], $s3Key, $bytes);

            $messages[] = "Uploaded {$bytes} bytes to s3://{$s3Config['bucket']}/{$s3Key}";
        }

        if ($localTarget !== null) {
            if ($retentionLimit !== null && $this->isLocalDirectoryTarget($schedule)) {
                $this->pruneLocalDirectoryForRetention(dirname($localTarget), $retentionLimit);
            }

            $this->progress->stage('Copying to local destination', $s3Config !== null ? 90 : null);
            $this->copyToLocalDestination($archivePath, $localTarget, $bytes);
            $messages[] = "Copied {$bytes} bytes to {$localTarget}";
        }

        return $messages;
    }

    /**
     * @return array{status: string, message: string, uuid?: string}
     */
    private function executeServerBackup(
        BackupMigrationSchedule $schedule,
        ?Server $server,
        bool $needsS3,
        bool $needsLocal,
        bool $effectiveDryRun,
    ): array {
        if (!$server instanceof Server) {
            return $this->recordResult($schedule, 'failed', 'A target server is required for server_backup mode.', $effectiveDryRun);
        }

        $localHost = $needsLocal ? $this->resolveWingsBackupHost($schedule->local_backup_host_id) : null;
        $s3Host = $needsS3 ? $this->resolveS3BackupHostForServerBackup($schedule) : null;
        $s3Config = $needsS3 ? $this->resolveS3Config($schedule) : null;
        $includedFolders = $schedule->normalizedIncludedFolders();

        $effectiveLimit = $this->resolveEffectiveServerBackupLimit($server, $schedule);
        $isDualTarget = $localHost instanceof BackupHost && $s3Host instanceof BackupHost;

        if ($isDualTarget) {
            if ($effectiveLimit < 1) {
                throw new RuntimeException("Dual backup mode requires a backup limit of at least 1 (effective limit is {$effectiveLimit} for server {$server->uuid}).");
            }

            $lockedLocalCount = $this->countLockedNonS3ServerBackups($server);

            if ($lockedLocalCount + 1 > $effectiveLimit) {
                throw new RuntimeException("Dual backup mode requires at least 1 available local backup slot (effective limit is {$effectiveLimit}, locked local backups: {$lockedLocalCount}).");
            }
        }

        if ($effectiveDryRun) {
            $this->progress->stage('Simulating backup');
            $targets = [];
            if ($localHost instanceof BackupHost) {
                $targets[] = "local wings backup on host #{$localHost->id} ({$localHost->name})";
            }
            if ($s3Host instanceof BackupHost) {
                $relayNote = ($s3Config !== null && $s3Config['panel_endpoint'])
                    ? " via panel S3 relay ({$s3Config['panel_endpoint']})"
                    : '';
                $targets[] = "S3 backup on host #{$s3Host->id} ({$s3Host->name}){$relayNote} (not counted in server panel; S3 backups never deleted)";
            }

            $folderNote = '';
            if ($includedFolders !== []) {
                $folderList = implode(', ', $includedFolders);
                try {
                    $ignored = $this->resolveIgnoredFilesForServerBackup($server, $schedule);
                    $folderNote = " with included_folders=[{$folderList}] (" . count($ignored) . ' Wings ignore rule(s))';
                } catch (Throwable $e) {
                    $folderNote = " with included_folders=[{$folderList}] (Wings directory listing unavailable during dry run: {$e->getMessage()})";
                }
            }

            $slotsNeeded = ($localHost instanceof BackupHost || $s3Host instanceof BackupHost) ? 1 : 0;
            $wouldPrune = $slotsNeeded > 0
                ? $this->simulateServerBackupPruning($server, $effectiveLimit, $slotsNeeded)
                : [];
            $pruneNote = $wouldPrune !== []
                ? "; would delete earliest unlocked local backup(s) to stay within limit ({$effectiveLimit}): " . implode(', ', $wouldPrune)
                : '';

            return $this->recordResult(
                $schedule,
                'dry_run',
                "Dry run: would initiate " . implode(' and ', $targets) . " for server {$server->uuid}{$folderNote}{$pruneNote}",
                true
            );
        }

        // Resolve the Wings ignore list before creating anything, so slow or unreachable nodes fail early.
        $this->progress->stage('Listing server files');
        $ignoredFiles = $this->resolveIgnoredFilesForServerBackup($server, $schedule);
        $initiated = [];
        $firstUuid = null;
        $localBackup = null;

        if ($localHost instanceof BackupHost) {
            $this->progress->stage('Pruning old local backups');
            $this->ensureServerBackupLimit($server, $effectiveLimit);
            $this->progress->stage('Starting Wings backup');
            $localBackup = $this->initiateNodeBackup($server, $localHost, "{$schedule->name} (Local)", $ignoredFiles);
            $firstUuid = $localBackup->uuid;
            $initiated[] = "Local ({$localBackup->uuid})";

            if ($s3Host instanceof BackupHost) {
                $this->waitForBackupCompletion($localBackup, $this->wingsBackupTimeout(), 'Wings creating local backup');
                $localBackup->refresh();

                if ($localBackup->completed_at === null || !$localBackup->is_successful) {
                    throw new RuntimeException("Local Wings backup {$localBackup->uuid} failed or timed out before S3 upload.");
                }
            }
        }

        if ($s3Host instanceof BackupHost && $s3Config !== null) {
            $s3BackupUuid = $this->relayWingsBackupToS3(
                $schedule,
                $server,
                $localBackup,
                $s3Config,
                $ignoredFiles,
                $effectiveLimit
            );
            $firstUuid ??= $s3BackupUuid;
            $initiated[] = "S3 ({$s3BackupUuid})";
        }

        return $this->recordResult(
            $schedule,
            'success',
            "Completed server backups for {$server->uuid}: " . implode(', ', $initiated),
            false,
            $firstUuid !== null ? ['uuid' => $firstUuid] : []
        );
    }

    /**
     * Download a completed Wings backup archive to the panel and upload it to S3 via the
     * panel-reachable endpoint (e.g. `http://minio:9000`), creating a temporary Wings backup
     * first when running in `s3_only` mode.
     *
     * S3 backups are intentionally NOT recorded in Pelican's `backups` table so they do not
     * count towards the server's panel backup limit and are never deleted by retention pruning.
     *
     * @param array<string, mixed> $s3Config
     * @param list<string> $ignoredFiles
     */
    private function relayWingsBackupToS3(
        BackupMigrationSchedule $schedule,
        Server $server,
        ?Backup $existingWingsBackup,
        array $s3Config,
        array $ignoredFiles,
        int $effectiveLimit,
    ): string {
        $wingsSchema = $this->backupAdapterService->get('wings');
        if (!$wingsSchema instanceof WingsBackupSchema) {
            throw new RuntimeException('Wings backup adapter is not registered.');
        }

        $downloadUser = User::query()->orderBy('id')->first();
        if (!$downloadUser instanceof User) {
            throw new RuntimeException('No panel user found to sign Wings backup download link.');
        }

        $createdTempWingsBackup = false;
        $sourceWingsBackup = $existingWingsBackup;

        if (!$sourceWingsBackup instanceof Backup) {
            $this->progress->stage('Pruning old local backups');
            $this->ensureServerBackupLimit($server, $effectiveLimit);
            $this->progress->stage('Starting Wings staging backup');
            $tempWingsHost = $this->resolveWingsBackupHost(null);
            $sourceWingsBackup = $this->initiateNodeBackup($server, $tempWingsHost, "{$schedule->name} (S3 Staging)", $ignoredFiles);
            $createdTempWingsBackup = true;

            $this->waitForBackupCompletion($sourceWingsBackup, $this->wingsBackupTimeout(), 'Wings creating staging backup');
            $sourceWingsBackup->refresh();

            if ($sourceWingsBackup->completed_at === null || !$sourceWingsBackup->is_successful) {
                throw new RuntimeException("Temporary Wings backup {$sourceWingsBackup->uuid} failed or timed out before S3 upload.");
            }
        }

        $s3Uuid = Str::uuid()->toString();
        $tempArchive = rtrim(sys_get_temp_dir(), '/') . '/' . self::TEMP_FILE_PREFIX . 's3-' . $s3Uuid . '.tar.gz';
        $this->trackTempFile($tempArchive);

        try {
            $this->progress->stage('Downloading backup from Wings', 0);
            $this->progress->range(0, 50);
            $expectedBytes = (int) ($sourceWingsBackup->bytes ?? 0);
            $downloadUrl = $wingsSchema->getDownloadLink($sourceWingsBackup, $downloadUser);
            $response = Http::timeout(1800)
                ->withOptions([
                    'progress' => function ($downloadTotal, $downloadedBytes) use ($expectedBytes): void {
                        $total = (int) $downloadTotal > 0 ? (int) $downloadTotal : $expectedBytes;
                        $this->progress->bytes((int) $downloadedBytes, $total);
                    },
                ])
                ->sink($tempArchive)
                ->get($downloadUrl);

            if (!$response->successful() || !is_file($tempArchive)) {
                throw new RuntimeException("Failed to download Wings backup {$sourceWingsBackup->uuid} (HTTP {$response->status()}).");
            }

            $bytes = filesize($tempArchive);
            if ($bytes === false || $bytes === 0) {
                throw new RuntimeException("Downloaded Wings backup {$sourceWingsBackup->uuid} is empty.");
            }

            $sha256 = hash_file('sha256', $tempArchive);
            if ($sha256 === false) {
                throw new RuntimeException("Failed to compute SHA-256 checksum for downloaded backup {$sourceWingsBackup->uuid}.");
            }

            $s3Key = $this->buildS3Key((string) $s3Config['prefix'], $server->uuid, $s3Uuid);
            $this->progress->stage('Uploading to S3', 50);
            $this->progress->range(50, 99);
            $s3 = $this->createS3Client($s3Config);
            $this->uploadFile($s3, (string) $s3Config['bucket'], $s3Key, $tempArchive, $bytes);
            $this->progress->stage('Verifying S3 upload', 99);
            $this->verifyUpload($s3, (string) $s3Config['bucket'], $s3Key, $bytes);

            $pelicanConfig = is_array($sourceWingsBackup->pelican_config) ? $sourceWingsBackup->pelican_config : null;
            if ($pelicanConfig !== null) {
                $s3->putObject([
                    'Bucket' => (string) $s3Config['bucket'],
                    'Key' => S3BackupSchema::configKey($s3Key),
                    'Body' => json_encode($pelicanConfig, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
                    'ContentType' => 'application/json',
                ]);
            }

            // Remove the temporary Wings staging backup after S3 upload completes.
            if ($createdTempWingsBackup) {
                $this->progress->stage('Removing staging backup', 99);
                $this->deleteBackupService->handle($sourceWingsBackup);
                $createdTempWingsBackup = false;
            }

            return $s3Uuid;
        } finally {
            $this->removeTempFile($tempArchive);

            if ($createdTempWingsBackup) {
                try {
                    $this->deleteBackupService->handle($sourceWingsBackup);
                } catch (Throwable) {
                    // Best-effort cleanup of temporary staging backup
                }
            }
        }
    }

    /**
     * @param list<string> $ignoredFiles
     */
    private function initiateNodeBackup(Server $server, BackupHost $backupHost, string $name, array $ignoredFiles = []): Backup
    {
        $schema = $this->backupAdapterService->get($backupHost->schema);
        if (!$schema) {
            throw new RuntimeException("Backup host #{$backupHost->id} has unknown backup adapter '{$backupHost->schema}'.");
        }

        return DB::transaction(function () use ($server, $backupHost, $schema, $name, $ignoredFiles): Backup {
            $backup = Backup::create([
                'server_id' => $server->id,
                'server_uuid' => $server->uuid,
                'node_id' => $server->node_id,
                'uuid' => Str::uuid()->toString(),
                'name' => trim($name) !== '' ? trim($name) : sprintf('Backup at %s', now()->toDateTimeString()),
                'ignored_files' => $ignoredFiles,
                'backup_host_id' => $backupHost->id,
                'is_locked' => false,
                'is_scheduled' => true,
                'pelican_config' => $this->configExporterService->handle($server),
            ]);

            $schema->createBackup($backup);

            return $backup;
        });
    }

    /**
     * Convert `included_folders` and `excluded_patterns` into Wings-compatible `ignored_files` rules
     * by listing directory entries via DaemonFileRepository and ignoring all non-selected entries.
     *
     * @return list<string>
     */
    private function resolveIgnoredFilesForServerBackup(Server $server, BackupMigrationSchedule $schedule): array
    {
        $includedFolders = array_map(
            static fn (string $path): string => trim($path, '/'),
            $schedule->normalizedIncludedFolders()
        );
        $excludedPatterns = $schedule->normalizedExcludedPatterns();

        if ($includedFolders === []) {
            return $excludedPatterns;
        }

        // Group required child names by parent directory so nested paths (e.g. "plugins/Essentials")
        // only keep the selected subpaths while ignoring sibling entries at each level.
        $keepByParent = ['' => []];
        $fullyIncludedPrefixes = [];

        foreach ($includedFolders as $folder) {
            if ($folder === '') {
                continue;
            }
            $fullyIncludedPrefixes[$folder] = true;
            $segments = explode('/', $folder);
            $prefix = '';
            foreach ($segments as $segment) {
                $keepByParent[$prefix][$segment] = true;
                $prefix = $prefix === '' ? $segment : "{$prefix}/{$segment}";
            }
        }

        $this->daemonFileRepository->setServer($server);
        $ignored = [];

        foreach ($keepByParent as $parent => $keepNames) {
            // If an ancestor folder itself is fully included (e.g. both "plugins" and "plugins/Essentials"),
            // do not ignore siblings inside "plugins".
            if ($parent !== '' && isset($fullyIncludedPrefixes[$parent])) {
                continue;
            }

            $dirPath = $parent === '' ? '/' : '/' . $parent;
            $entries = $this->listWingsDirectory($server, $dirPath);

            if (isset($entries['error'])) {
                throw new RuntimeException("Wings error listing '{$dirPath}': {$entries['error']}");
            }

            foreach ($entries as $entry) {
                $name = $entry['name'] ?? null;
                if (!is_string($name) || $name === '') {
                    continue;
                }

                if (!isset($keepNames[$name])) {
                    $ignored[] = $parent === '' ? $name : "{$parent}/{$name}";
                }
            }
        }

        foreach ($excludedPatterns as $pattern) {
            $ignored[] = $pattern;
        }

        return array_values(array_unique($ignored));
    }

    /**
     * List a server directory through Wings with a longer timeout and retries than the node default,
     * since large game servers can take well over 15 seconds to answer.
     *
     * @return array<int|string, mixed>
     */
    private function listWingsDirectory(Server $server, string $dirPath): array
    {
        try {
            $response = $this->daemonFileRepository
                ->getHttpClient()
                ->connectTimeout(15)
                ->timeout(self::WINGS_LIST_TIMEOUT_SECONDS)
                ->retry(self::WINGS_LIST_ATTEMPTS, 3000, throw: false)
                ->get("/api/servers/{$server->uuid}/files/list-directory", ['directory' => $dirPath]);
        } catch (RequestException $e) {
            $response = $e->response;
        } catch (ConnectionException $e) {
            throw new RuntimeException(sprintf(
                "Wings on node '%s' did not answer listing '%s' after %d attempts (%ds timeout each): %s",
                $server->node?->name ?? $server->node_id,
                $dirPath,
                self::WINGS_LIST_ATTEMPTS,
                self::WINGS_LIST_TIMEOUT_SECONDS,
                $e->getMessage()
            ), 0, $e);
        }

        if (!$response->successful()) {
            $error = $response->json('errors.0.detail') ?? $response->json('error') ?? $response->body();
            throw new RuntimeException("Wings error listing '{$dirPath}' (HTTP {$response->status()}): " . Str::limit((string) $error, 300));
        }

        $entries = $response->json();
        if (!is_array($entries)) {
            throw new RuntimeException("Wings returned an invalid directory listing for '{$dirPath}'.");
        }

        return $entries;
    }

    private function waitForBackupCompletion(Backup $backup, int $timeoutSeconds, string $stage = 'Waiting for Wings backup'): void
    {
        $started = time();
        $deadline = $started + $timeoutSeconds;

        while (time() < $deadline) {
            $fresh = $backup->fresh();
            if ($fresh === null || $fresh->completed_at !== null) {
                return;
            }

            $elapsed = time() - $started;
            $this->progress->stage(sprintf('%s (%dm %02ds)', $stage, intdiv($elapsed, 60), $elapsed % 60));
            sleep(2);
        }

        throw new RuntimeException("Wings backup {$backup->uuid} did not finish within {$timeoutSeconds} seconds.");
    }

    private function resolveWingsBackupHost(?int $hostId): BackupHost
    {
        $host = $hostId
            ? BackupHost::query()->where('id', $hostId)->where('schema', 'wings')->first()
            : BackupHost::query()->where('schema', 'wings')->orderBy('id')->first();

        if (!$host instanceof BackupHost) {
            throw new RuntimeException('No local (wings) BackupHost is configured.');
        }

        return $host;
    }

    private function resolveS3BackupHostForServerBackup(BackupMigrationSchedule $schedule): BackupHost
    {
        if ($schedule->s3_profile_source === BackupMigrationSchedule::S3_SOURCE_CUSTOM) {
            $s3Config = $this->resolveS3Config($schedule);

            return BackupHost::query()->updateOrCreate(
                ['name' => "backup-scheduler:{$schedule->id}"],
                [
                    'schema' => 's3',
                    'configuration' => array_filter([
                        'region' => $s3Config['region'],
                        'key' => $s3Config['key'],
                        'secret' => $s3Config['secret'],
                        'bucket' => $s3Config['bucket'],
                        'endpoint' => $s3Config['endpoint'],
                        'use_path_style_endpoint' => $s3Config['use_path_style'],
                        'use_presigned_requests' => false,
                    ], static fn ($v): bool => $v !== null),
                ]
            );
        }

        $host = $schedule->backup_host_id
            ? BackupHost::query()->where('id', $schedule->backup_host_id)->where('schema', 's3')->first()
            : BackupHost::query()->where('schema', 's3')->orderBy('id')->first();

        if (!$host instanceof BackupHost) {
            throw new RuntimeException('No S3 BackupHost is configured.');
        }

        return $host;
    }

    private function isServerOnline(Server $server): bool
    {
        try {
            $details = $this->daemonServerRepository->setServer($server)->getDetails(10);

            return ($details['state'] ?? null) === 'running';
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Resolve S3 connection settings from either a custom profile on the schedule or a Pelican BackupHost.
     *
     * @return array{
     *     backup_host_id: ?int,
     *     bucket: string,
     *     region: string,
     *     endpoint: ?string,
     *     panel_endpoint: ?string,
     *     key: string,
     *     secret: string,
     *     prefix: string,
     *     use_path_style: bool
     * }
     */
    private function resolveS3Config(BackupMigrationSchedule $schedule): array
    {
        if ($schedule->s3_profile_source === BackupMigrationSchedule::S3_SOURCE_CUSTOM) {
            $bucket = trim((string) $schedule->custom_s3_bucket);
            $key = trim((string) $schedule->custom_s3_key);
            $secret = (string) $schedule->custom_s3_secret;

            if ($bucket === '' || $key === '' || $secret === '') {
                throw new RuntimeException('Custom S3 profile is missing bucket, access key, or secret key.');
            }

            $endpoint = $this->nonEmptyOrNull($schedule->custom_s3_endpoint);
            $internalOverride = $this->nonEmptyOrNull($schedule->custom_s3_internal_endpoint)
                ?? $this->nonEmptyOrNull($schedule->s3_internal_endpoint);

            return [
                'backup_host_id' => null,
                'bucket' => $bucket,
                'region' => trim((string) ($schedule->custom_s3_region ?: 'us-east-1')),
                'endpoint' => $endpoint,
                'panel_endpoint' => $this->resolvePanelEndpoint($endpoint, $internalOverride),
                'key' => $key,
                'secret' => $secret,
                'prefix' => trim((string) $schedule->custom_s3_prefix, '/'),
                'use_path_style' => (bool) $schedule->custom_s3_use_path_style,
            ];
        }

        $config = $this->resolveBackupHostConfig($schedule->backup_host_id);
        $internalOverride = $this->nonEmptyOrNull($schedule->s3_internal_endpoint) ?? $config['internal_endpoint'];

        return [
            'backup_host_id' => $schedule->backup_host_id,
            'bucket' => $config['bucket'],
            'region' => $config['region'],
            'endpoint' => $config['endpoint'],
            'panel_endpoint' => $this->resolvePanelEndpoint($config['endpoint'], $internalOverride),
            'key' => $config['key'],
            'secret' => $config['secret'],
            'prefix' => $config['prefix'],
            'use_path_style' => $config['use_path_style'],
        ];
    }

    /**
     * Dynamically inspect `backup_hosts` columns (including Pelican's `configuration` JSON column)
     * and extract S3 connection settings.
     *
     * @return array{bucket: string, region: string, endpoint: ?string, internal_endpoint: ?string, key: string, secret: string, prefix: string, use_path_style: bool}
     */
    private function resolveBackupHostConfig(?int $backupHostId): array
    {
        if (!$backupHostId || !Schema::hasTable('backup_hosts')) {
            throw new RuntimeException('Backup host is not configured or backup_hosts table is missing.');
        }

        $columns = Schema::getColumnListing('backup_hosts');
        $row = (array) DB::table('backup_hosts')->where('id', $backupHostId)->first();

        if ($row === []) {
            throw new RuntimeException("Backup host #{$backupHostId} not found.");
        }

        $nested = [];
        foreach (['configuration', 'config', 'settings', 'disk_config'] as $jsonCol) {
            if (in_array($jsonCol, $columns, true) && is_string($row[$jsonCol] ?? null)) {
                $decoded = json_decode($row[$jsonCol], true);
                if (is_array($decoded)) {
                    $nested = array_merge($nested, $decoded);
                }
            }
        }

        $data = array_merge($nested, $row);

        $bucket = (string) ($data['bucket'] ?? $data['s3_bucket'] ?? '');
        $key = (string) ($data['access_key_id'] ?? $data['access_key'] ?? $data['key'] ?? '');
        $secret = (string) ($data['secret_access_key'] ?? $data['secret_key'] ?? $data['secret'] ?? '');

        if ($bucket === '' || $key === '' || $secret === '') {
            throw new RuntimeException("Backup host #{$backupHostId} is missing S3 bucket or credentials.");
        }

        return [
            'bucket' => $bucket,
            'region' => (string) ($data['region'] ?? $data['default_region'] ?? 'us-east-1'),
            'endpoint' => $this->nonEmptyOrNull($data['endpoint'] ?? null),
            'internal_endpoint' => $this->nonEmptyOrNull($data['internal_endpoint'] ?? null),
            'key' => $key,
            'secret' => $secret,
            'prefix' => trim((string) ($data['prefix'] ?? $data['path_prefix'] ?? ''), '/'),
            'use_path_style' => (bool) ($data['use_path_style_endpoint'] ?? $data['path_style'] ?? false),
        ];
    }

    /**
     * Resolve the endpoint reachable from inside the panel container, falling back to the optional
     * `backup-scheduler.fallback_s3_endpoint` when the configured endpoint is unreachable from the container.
     */
    private function resolvePanelEndpoint(?string $endpoint, ?string $internalEndpoint): ?string
    {
        if ($internalEndpoint !== null) {
            return $internalEndpoint;
        }

        if ($endpoint === null) {
            return null;
        }

        if ($this->isEndpointReachable($endpoint)) {
            return $endpoint;
        }

        $fallback = $this->nonEmptyOrNull(config('backup-scheduler.fallback_s3_endpoint'));
        if ($fallback !== null && $this->isEndpointReachable($fallback)) {
            return $fallback;
        }

        return $endpoint;
    }

    private function wingsBackupTimeout(): int
    {
        return max(60, (int) config('backup-scheduler.wings_backup_timeout', 600));
    }

    private function isEndpointReachable(string $url): bool
    {
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['host'])) {
            return false;
        }

        $host = $parts['host'];
        $port = $parts['port'] ?? (($parts['scheme'] ?? 'http') === 'https' ? 443 : 80);

        $socket = @stream_socket_client("tcp://{$host}:{$port}", $errno, $errstr, 1.5);
        if ($socket === false) {
            return false;
        }

        fclose($socket);

        return true;
    }

    private function resolveLocalDestinationPath(
        BackupMigrationSchedule $schedule,
        string $sourcePath,
        string $backupUuid,
    ): string {
        $dest = trim((string) $schedule->local_destination_path);
        if ($dest === '') {
            throw new RuntimeException('Local destination path is required when local backup is enabled.');
        }

        $isDirectoryTarget = str_ends_with($dest, '/')
            || is_dir($dest)
            || pathinfo($dest, PATHINFO_EXTENSION) === '';

        if ($isDirectoryTarget) {
            return rtrim($dest, '/') . '/' . $backupUuid . '-' . basename($sourcePath);
        }

        return $dest;
    }

    private function copyToLocalDestination(string $sourcePath, string $targetPath, int $expectedBytes): void
    {
        $dir = dirname($targetPath);
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException("Failed to create local backup directory: {$dir}");
        }

        if (!copy($sourcePath, $targetPath)) {
            throw new RuntimeException("Failed to copy backup to local destination: {$targetPath}");
        }

        $copiedBytes = filesize($targetPath);
        if ($copiedBytes !== $expectedBytes) {
            throw new RuntimeException("Local backup size mismatch at {$targetPath}: expected {$expectedBytes} bytes, got {$copiedBytes}.");
        }
    }

    private function buildS3Key(string $prefix, string $serverUuid, string $backupUuid): string
    {
        $parts = array_filter([$prefix, $serverUuid, "{$backupUuid}.tar.gz"], static fn (string $v): bool => $v !== '');

        return implode('/', $parts);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function createS3Client(array $config): S3Client
    {
        $clientConfig = [
            'version' => 'latest',
            'region' => $config['region'],
            'credentials' => [
                'key' => $config['key'],
                'secret' => $config['secret'],
            ],
            'use_path_style_endpoint' => $config['use_path_style'],
        ];

        $endpoint = $config['panel_endpoint'] ?? $config['endpoint'] ?? null;
        if ($endpoint !== null) {
            $clientConfig['endpoint'] = $endpoint;
        }

        return new S3Client($clientConfig);
    }

    private function uploadFile(S3Client $s3, string $bucket, string $key, string $path, int $bytes): void
    {
        $this->progress->bytes(0, $bytes);

        if ($bytes < self::MULTIPART_THRESHOLD_BYTES) {
            $stream = fopen($path, 'rb');
            if ($stream === false) {
                throw new RuntimeException("Unable to open file for reading: {$path}");
            }

            try {
                $s3->putObject([
                    'Bucket' => $bucket,
                    'Key' => $key,
                    'Body' => $stream,
                    'ContentLength' => $bytes,
                    '@http' => [
                        'progress' => function ($dlTotal, $dlNow, $ulTotal, $ulNow) use ($bytes): void {
                            $this->progress->bytes(min((int) $ulNow, $bytes), $bytes);
                        },
                    ],
                ]);
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }

            $this->progress->bytes($bytes, $bytes);

            return;
        }

        $upload = $s3->createMultipartUpload([
            'Bucket' => $bucket,
            'Key' => $key,
        ]);
        $uploadId = (string) $upload['UploadId'];

        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException("Unable to open file for multipart upload: {$path}");
        }
        $stream = Utils::streamFor($handle);

        $parts = [];
        $partNumber = 1;
        $offset = 0;

        try {
            while ($offset < $bytes) {
                $length = min(self::MULTIPART_PART_BYTES, $bytes - $offset);
                $partOffset = $offset;

                // LimitStream reads straight from the file; nothing larger than a socket buffer is held in memory.
                $result = $s3->uploadPart([
                    'Bucket' => $bucket,
                    'Key' => $key,
                    'UploadId' => $uploadId,
                    'PartNumber' => $partNumber,
                    'Body' => new LimitStream($stream, $length, $offset),
                    'ContentLength' => $length,
                    '@http' => [
                        'progress' => function ($dlTotal, $dlNow, $ulTotal, $ulNow) use ($partOffset, $length, $bytes): void {
                            $this->progress->bytes($partOffset + min((int) $ulNow, $length), $bytes);
                        },
                    ],
                ]);

                $parts[] = [
                    'PartNumber' => $partNumber,
                    'ETag' => $result['ETag'],
                ];
                $partNumber++;
                $offset += $length;
                $this->progress->bytes($offset, $bytes);
            }

            $s3->completeMultipartUpload([
                'Bucket' => $bucket,
                'Key' => $key,
                'UploadId' => $uploadId,
                'MultipartUpload' => ['Parts' => $parts],
            ]);
        } catch (Throwable $e) {
            $s3->abortMultipartUpload([
                'Bucket' => $bucket,
                'Key' => $key,
                'UploadId' => $uploadId,
            ]);

            throw $e;
        } finally {
            $stream->close();
        }
    }

    private function verifyUpload(S3Client $s3, string $bucket, string $key, int $expectedBytes): void
    {
        $head = $s3->headObject([
            'Bucket' => $bucket,
            'Key' => $key,
        ]);

        $actualBytes = isset($head['ContentLength']) ? (int) $head['ContentLength'] : -1;
        if ($actualBytes !== $expectedBytes) {
            throw new RuntimeException("S3 size mismatch for {$key}: expected {$expectedBytes} bytes, got {$actualBytes}.");
        }
    }

    /**
     * Determine the effective backup limit for a server and schedule.
     *
     * @throws RuntimeException when server backups are disabled (backup_limit <= 0)
     */
    private function resolveEffectiveServerBackupLimit(Server $server, BackupMigrationSchedule $schedule): int
    {
        $serverLimit = (int) $server->backup_limit;
        if ($serverLimit <= 0) {
            throw new RuntimeException("Backups are disabled for server {$server->uuid} (backup_limit is {$serverLimit}).");
        }

        $scheduleRetention = $this->resolveScheduleRetentionLimit($schedule);
        if ($scheduleRetention !== null) {
            return min($serverLimit, $scheduleRetention);
        }

        return $serverLimit;
    }

    private function resolveScheduleRetentionLimit(BackupMigrationSchedule $schedule): ?int
    {
        $raw = $schedule->getAttribute('retention_count') ?? $schedule->getAttribute('max_backups');
        if ($raw === null || $raw === '') {
            return null;
        }

        $limit = (int) $raw;

        return $limit > 0 ? $limit : null;
    }

    /**
     * Ensure the server has room for at least one new backup without exceeding $limit.
     * Deletes the earliest non-locked backups via Pelican's DeleteBackupService.
     *
     * @return list<string>
     */
    private function ensureServerBackupLimit(Server $server, int $limit): array
    {
        if ($limit <= 0) {
            throw new RuntimeException("Backups are disabled for server {$server->uuid} (effective limit is {$limit}).");
        }

        $deleted = [];

        while ($this->countServerBackups($server) >= $limit) {
            $oldest = $this->findEarliestUnlockedBackup($server);

            if (!$oldest instanceof Backup) {
                throw new RuntimeException("Backup limit ({$limit}) reached and no unlocked backups are available to delete.");
            }

            $label = "{$oldest->uuid} ({$oldest->name})";
            $this->deleteBackupService->handle($oldest);
            $deleted[] = $label;
        }

        return $deleted;
    }

    /**
     * Simulate which earliest unlocked non-S3 backups would be deleted to make room for $slotsNeeded new local backup(s).
     *
     * @return list<string>
     */
    private function simulateServerBackupPruning(Server $server, int $limit, int $slotsNeeded = 1): array
    {
        if ($limit <= 0) {
            throw new RuntimeException("Backups are disabled for server {$server->uuid} (effective limit is {$limit}).");
        }

        $excess = $this->countServerBackups($server) + $slotsNeeded - $limit;
        if ($excess <= 0) {
            return [];
        }

        $candidates = $this->nonS3ServerBackupsQuery($server)
            ->where('is_locked', false)
            ->orderBy('created_at', 'asc')
            ->orderBy('id', 'asc')
            ->limit($excess)
            ->get();

        if ($candidates->count() < $excess) {
            throw new RuntimeException("Backup limit ({$limit}) reached and no unlocked local backups are available to delete.");
        }

        return $candidates
            ->map(static fn (Backup $backup): string => "{$backup->uuid} ({$backup->name})")
            ->values()
            ->all();
    }

    private function nonS3ServerBackupsQuery(Server $server): Builder
    {
        return Backup::query()
            ->where('server_id', $server->id)
            ->where(static function (Builder $query): void {
                $query->whereNull('backup_host_id')
                    ->orWhereHas('backupHost', static function (Builder $hostQuery): void {
                        $hostQuery->where('schema', '!=', 's3');
                    });
            });
    }

    private function countServerBackups(Server $server): int
    {
        return $this->nonS3ServerBackupsQuery($server)->count();
    }

    private function countLockedNonS3ServerBackups(Server $server): int
    {
        return $this->nonS3ServerBackupsQuery($server)
            ->where('is_locked', true)
            ->count();
    }

    private function findEarliestUnlockedBackup(Server $server): ?Backup
    {
        return $this->nonS3ServerBackupsQuery($server)
            ->where('is_locked', false)
            ->orderBy('created_at', 'asc')
            ->orderBy('id', 'asc')
            ->first();
    }

    /**
     * @param array<string, mixed>|null $s3Config
     */
    private function buildCustomPathDryRunPruneNote(
        BackupMigrationSchedule $schedule,
        ?array $s3Config,
        ?string $localTarget,
    ): string {
        $notes = [];
        $retentionLimit = $this->resolveScheduleRetentionLimit($schedule);

        if ($s3Config !== null) {
            $notes[] = 'S3 backup is not added to server panel and S3 objects are never deleted';
        }

        if ($localTarget !== null && $retentionLimit !== null && $this->isLocalDirectoryTarget($schedule)) {
            $files = $this->listLocalDirectoryFilesForRetention(dirname($localTarget));
            $excess = count($files) + 1 - $retentionLimit;
            if ($excess > 0) {
                $pruneFiles = array_map('basename', array_slice($files, 0, $excess));
                $notes[] = "would delete oldest local file(s) to stay within retention ({$retentionLimit}): " . implode(', ', $pruneFiles);
            }
        }

        return $notes !== [] ? '; ' . implode('; ', $notes) : '';
    }

    private function isLocalDirectoryTarget(BackupMigrationSchedule $schedule): bool
    {
        $dest = trim((string) $schedule->local_destination_path);
        if ($dest === '') {
            return false;
        }

        return str_ends_with($dest, '/')
            || is_dir($dest)
            || pathinfo($dest, PATHINFO_EXTENSION) === '';
    }

    private function pruneLocalDirectoryForRetention(string $dir, int $limit): void
    {
        $files = $this->listLocalDirectoryFilesForRetention($dir);
        $excess = count($files) + 1 - $limit;
        if ($excess <= 0) {
            return;
        }

        foreach (array_slice($files, 0, $excess) as $file) {
            @unlink($file);
        }
    }

    /**
     * @return list<string>
     */
    private function listLocalDirectoryFilesForRetention(string $dir): array
    {
        if (!is_dir($dir)) {
            return [];
        }

        $entries = scandir($dir);
        if ($entries === false) {
            return [];
        }

        $files = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = rtrim($dir, '/') . '/' . $entry;
            if (is_file($path) && !is_link($path) && preg_match(self::LOCAL_BACKUP_NAME_PATTERN, $entry) === 1) {
                $mtime = filemtime($path);
                $files[] = [
                    'path' => $path,
                    'mtime' => $mtime !== false ? $mtime : 0,
                ];
            }
        }

        usort($files, static fn (array $a, array $b): int => $a['mtime'] <=> $b['mtime'] ?: strcmp($a['path'], $b['path']));

        return array_column($files, 'path');
    }

    private function nonEmptyOrNull(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }

    /**
     * @param array<string, mixed> $extra
     * @return array{status: string, message: string, uuid?: string, key?: string, bytes?: int, local_path?: string}
     */
    private function recordResult(
        BackupMigrationSchedule $schedule,
        string $status,
        string $message,
        bool $dryRun,
        array $extra = [],
    ): array {
        // Manual dry runs leave the schedule untouched; schedule-level dry runs are still recorded.
        if ($this->persistResult) {
            $schedule->forceFill([
                'last_run_at' => now(),
                'next_run_at' => $schedule->computeNextRun(),
                'last_status' => $status,
                'last_message' => $message,
            ])->save();
        }

        $this->progress->finish($status, $message);

        return array_merge(['status' => $status, 'message' => $message], $extra);
    }

    /**
     * Record an exception thrown during a run on both the schedule and the run row.
     */
    public function recordFailure(BackupMigrationSchedule $schedule, Throwable $e, bool $dryRun = false, ?BackupScheduleRun $run = null): void
    {
        $message = $e->getMessage() !== '' ? $e->getMessage() : $e::class;

        if (!$dryRun) {
            try {
                $schedule->forceFill([
                    'last_run_at' => now(),
                    'next_run_at' => $schedule->computeNextRun(),
                    'last_status' => 'failed',
                    'last_message' => $message,
                ])->save();
            } catch (Throwable) {
                // Ignore: an invalid cron expression must not hide the original error.
            }
        }

        (new RunProgress($run))->finish('failed', $message);
    }

    /**
     * Delete leftover temporary archives (e.g. from a killed process) older than $maxAgeSeconds.
     *
     * @return list<string> removed paths
     */
    public static function cleanupStaleTempFiles(int $maxAgeSeconds = 6 * 3600): array
    {
        $pattern = rtrim(sys_get_temp_dir(), '/') . '/' . self::TEMP_FILE_PREFIX . '*.tar.gz';
        $removed = [];

        foreach (glob($pattern) ?: [] as $file) {
            $mtime = @filemtime($file);
            if ($mtime !== false && $mtime < time() - $maxAgeSeconds && @unlink($file)) {
                $removed[] = $file;
            }
        }

        return $removed;
    }

    private function trackTempFile(string $path): void
    {
        self::$tempFiles[$path] = true;

        if (!self::$shutdownRegistered) {
            self::$shutdownRegistered = true;
            // Runs even after a fatal error (e.g. memory exhaustion), so archives are not orphaned.
            register_shutdown_function(static function (): void {
                foreach (array_keys(self::$tempFiles) as $file) {
                    if (is_file($file)) {
                        @unlink($file);
                    }
                }
            });
        }
    }

    private function removeTempFile(string $path): void
    {
        if (is_file($path)) {
            @unlink($path);
        }

        unset(self::$tempFiles[$path]);
    }
}
