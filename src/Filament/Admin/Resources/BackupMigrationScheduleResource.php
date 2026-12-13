<?php

declare(strict_types=1);

namespace BackupScheduler\Filament\Admin\Resources;

use App\Models\Server;
use BackedEnum;
use BackupScheduler\Filament\Admin\Resources\BackupMigrationScheduleResource\Pages;
use BackupScheduler\Models\BackupMigrationSchedule;
use Closure;
use Cron\CronExpression;
use BackupScheduler\Models\BackupScheduleRun;
use BackupScheduler\Services\BackgroundRunner;
use BackupScheduler\Support\LabeledActions;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ViewColumn;
use Filament\Support\Enums\Width;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Filament\Tables\Table;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema as DbSchema;
use Throwable;
use UnitEnum;

class BackupMigrationScheduleResource extends Resource
{
    protected static ?string $model = BackupMigrationSchedule::class;

    protected static BackedEnum|string|null $navigationIcon = 'heroicon-o-clock';

    protected static UnitEnum|string|null $navigationGroup = 'Backups';

    protected static ?string $navigationLabel = 'Backup Schedules';

    /**
     * Schedules can read, copy and delete any file the panel can reach and send it to any S3 bucket,
     * so only root admins may see or manage them (not admins with a limited role).
     */
    public static function isRootAdmin(): bool
    {
        $user = auth()->user();

        return $user !== null && method_exists($user, 'isRootAdmin') && $user->isRootAdmin();
    }

    public static function canAccess(): bool
    {
        return self::isRootAdmin();
    }

    public static function canViewAny(): bool
    {
        return self::isRootAdmin();
    }

    public static function canCreate(): bool
    {
        return self::isRootAdmin();
    }

    public static function canEdit(\Illuminate\Database\Eloquent\Model $record): bool
    {
        return self::isRootAdmin();
    }

    public static function canDelete(\Illuminate\Database\Eloquent\Model $record): bool
    {
        return self::isRootAdmin();
    }

    public static function canDeleteAny(): bool
    {
        return self::isRootAdmin();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Tabs::make('schedule')
                ->tabs(array_map(
                    static fn (array $step): Tab => Tab::make($step['label'])
                        ->icon($step['icon'])
                        ->schema($step['schema']),
                    self::formSteps()
                ))
                ->persistTabInQueryString('section')
                ->columnSpanFull(),
        ]);
    }

    /**
     * Wizard steps for the create page; the same groups are tabs on the edit page.
     *
     * @return list<Step>
     */
    public static function wizardSteps(): array
    {
        return array_map(
            static fn (array $step): Step => Step::make($step['label'])
                ->icon($step['icon'])
                ->description($step['description'])
                ->schema($step['schema']),
            self::formSteps()
        );
    }

    /**
     * @return list<array{label: string, icon: string, description: string, schema: array<int, mixed>}>
     */
    public static function formSteps(): array
    {
        $isCustomPath = static fn (Get $get): bool => ($get('mode') ?? BackupMigrationSchedule::MODE_CUSTOM_PATH) === BackupMigrationSchedule::MODE_CUSTOM_PATH;
        $isServerBackup = static fn (Get $get): bool => !$isCustomPath($get);
        $usesS3 = static fn (Get $get): bool => in_array(
            $get('target_mode') ?? BackupMigrationSchedule::TARGET_DUAL,
            [BackupMigrationSchedule::TARGET_DUAL, BackupMigrationSchedule::TARGET_S3_ONLY],
            true
        );
        $usesLocal = static fn (Get $get): bool => in_array(
            $get('target_mode') ?? BackupMigrationSchedule::TARGET_DUAL,
            [BackupMigrationSchedule::TARGET_DUAL, BackupMigrationSchedule::TARGET_LOCAL_ONLY],
            true
        );
        $isCustomS3 = static fn (Get $get): bool => $get('s3_profile_source') === BackupMigrationSchedule::S3_SOURCE_CUSTOM;
        $isHostS3 = static fn (Get $get): bool => !$isCustomS3($get);

        return [
            [
                'label' => 'Source',
                'icon' => 'heroicon-o-server-stack',
                'description' => 'What to back up',
                'schema' => [
                    TextInput::make('name')
                        ->label('Schedule name')
                        ->placeholder('e.g. Zomboid nightly')
                        ->required()
                        ->maxLength(255)
                        ->columnSpanFull(),

                    Radio::make('mode')
                        ->label('What should be backed up?')
                        ->options([
                            BackupMigrationSchedule::MODE_SERVER_BACKUP => 'Game server',
                            BackupMigrationSchedule::MODE_CUSTOM_PATH => 'Custom path on the panel host',
                        ])
                        ->descriptions([
                            BackupMigrationSchedule::MODE_SERVER_BACKUP => 'Wings creates a backup of the server\'s files (optionally only selected folders).',
                            BackupMigrationSchedule::MODE_CUSTOM_PATH => 'Upload an existing .tar.gz, or archive folders that are visible to the panel container.',
                        ])
                        ->default(BackupMigrationSchedule::MODE_CUSTOM_PATH)
                        ->required()
                        ->live()
                        ->columnSpanFull(),

                    Select::make('server_id')
                        ->label('Server')
                        ->options(fn (): array => Server::query()->orderBy('name')->pluck('name', 'id')->all())
                        ->searchable()
                        ->nullable()
                        ->placeholder('None (global)')
                        ->helperText(fn (Get $get): string => $isServerBackup($get)
                            ? 'The server Wings should back up.'
                            : 'Optional. Used for the S3 key path and the "only when online" check.')
                        ->required($isServerBackup),

                    TextInput::make('source_path')
                        ->label('Source path')
                        ->maxLength(1024)
                        ->placeholder('/var/lib/pelican/custom-backups/world.tar.gz')
                        ->helperText('A .tar.gz file to upload, or the base directory for the folders below. Leave empty if every folder is an absolute path.')
                        ->visible($isCustomPath)
                        ->required(fn (Get $get): bool => $isCustomPath($get) && empty($get('included_folders'))),

                    TagsInput::make('included_folders')
                        ->label('Only include these folders')
                        ->placeholder('e.g. world, saves, config/mods; press Enter after each')
                        ->helperText(fn (Get $get): string => $isServerBackup($get)
                            ? 'Paths relative to the server root. Everything else is skipped. Leave empty to back up the whole server.'
                            : 'Relative to the source path, or absolute. They are archived into a temporary .tar.gz.')
                        ->live()
                        ->nullable()
                        ->columnSpanFull(),

                    TagsInput::make('excluded_patterns')
                        ->label('Exclude patterns')
                        ->placeholder('e.g. *.log, cache/, *.tmp')
                        ->helperText('Optional glob patterns to skip (tar --exclude or Wings ignore rules).')
                        ->nullable()
                        ->columnSpanFull(),
                ],
            ],
            [
                'label' => 'Destination',
                'icon' => 'heroicon-o-cloud-arrow-up',
                'description' => 'Where backups go',
                'schema' => [
                    Radio::make('target_mode')
                        ->label('Store backups in')
                        ->options([
                            BackupMigrationSchedule::TARGET_DUAL => 'S3 and local',
                            BackupMigrationSchedule::TARGET_S3_ONLY => 'S3 only',
                            BackupMigrationSchedule::TARGET_LOCAL_ONLY => 'Local only',
                        ])
                        ->descriptions([
                            BackupMigrationSchedule::TARGET_DUAL => 'A local copy for quick restores plus an off-site S3 copy.',
                            BackupMigrationSchedule::TARGET_S3_ONLY => 'Only the off-site copy is kept.',
                            BackupMigrationSchedule::TARGET_LOCAL_ONLY => 'Only the local copy is kept.',
                        ])
                        ->default(BackupMigrationSchedule::TARGET_DUAL)
                        ->required()
                        ->live()
                        ->columnSpanFull(),

                    Section::make('S3')
                        ->icon('heroicon-o-cloud')
                        ->description('S3 copies are not counted against the server\'s backup limit and are never pruned.')
                        ->visible($usesS3)
                        ->schema([
                            Radio::make('s3_profile_source')
                                ->label('Credentials')
                                ->options([
                                    BackupMigrationSchedule::S3_SOURCE_HOST => 'Use an existing S3 backup host',
                                    BackupMigrationSchedule::S3_SOURCE_CUSTOM => 'Enter custom S3 details',
                                ])
                                ->default(BackupMigrationSchedule::S3_SOURCE_HOST)
                                ->inline()
                                ->required()
                                ->live()
                                ->columnSpanFull(),

                            Select::make('backup_host_id')
                                ->label('S3 backup host')
                                ->options(fn (): array => self::backupHostOptions('s3'))
                                ->searchable()
                                ->nullable()
                                ->visible($isHostS3)
                                ->required(fn (Get $get): bool => $usesS3($get) && $isHostS3($get)),

                            TextInput::make('s3_internal_endpoint')
                                ->label('Internal endpoint override')
                                ->placeholder('http://minio:9000')
                                ->helperText('Only needed if the panel container can\'t reach the host\'s public endpoint.')
                                ->maxLength(512)
                                ->visible($isHostS3),

                            TextInput::make('custom_s3_endpoint')
                                ->label('Endpoint')
                                ->placeholder('https://s3.example.com')
                                ->maxLength(512)
                                ->visible($isCustomS3),

                            TextInput::make('custom_s3_bucket')
                                ->label('Bucket')
                                ->placeholder('pelican-backups')
                                ->maxLength(255)
                                ->visible($isCustomS3)
                                ->required($isCustomS3),

                            TextInput::make('custom_s3_region')
                                ->label('Region')
                                ->default('eu-west-custom')
                                ->maxLength(64)
                                ->visible($isCustomS3)
                                ->required($isCustomS3),

                            TextInput::make('custom_s3_prefix')
                                ->label('Key prefix')
                                ->placeholder('optional/folder')
                                ->maxLength(255)
                                ->visible($isCustomS3),

                            TextInput::make('custom_s3_key')
                                ->label('Access key ID')
                                ->visible($isCustomS3)
                                ->required($isCustomS3),

                            TextInput::make('custom_s3_secret')
                                ->label('Secret access key')
                                ->password()
                                ->revealable()
                                // Never send the stored secret back to the browser; leave empty to keep it.
                                ->formatStateUsing(static fn (): ?string => null)
                                ->dehydrated(static fn (?string $state): bool => filled($state))
                                ->placeholder(static fn (?BackupMigrationSchedule $record): ?string => filled($record?->getRawOriginal('custom_s3_secret')) ? 'Saved (leave empty to keep it)' : null)
                                ->visible($isCustomS3)
                                ->required(static fn (Get $get, ?BackupMigrationSchedule $record): bool => $isCustomS3($get) && blank($record?->getRawOriginal('custom_s3_secret'))),

                            TextInput::make('custom_s3_internal_endpoint')
                                ->label('Internal endpoint override')
                                ->placeholder('http://minio:9000')
                                ->maxLength(512)
                                ->visible($isCustomS3),

                            Toggle::make('custom_s3_use_path_style')
                                ->label('Path-style URLs')
                                ->helperText('Required by most self-hosted S3 servers (e.g. MinIO, Garage, RustFS).')
                                ->default(true)
                                ->visible($isCustomS3),
                        ])
                        ->columns(2)
                        ->columnSpanFull(),

                    Section::make('Local')
                        ->icon('heroicon-o-server')
                        ->visible($usesLocal)
                        ->schema([
                            Select::make('local_backup_host_id')
                                ->label('Wings backup host')
                                ->options(fn (): array => self::backupHostOptions('wings'))
                                ->placeholder('First Wings backup host')
                                ->helperText('The backup appears in the server\'s Backups tab and counts against its backup limit; the oldest unlocked one is pruned when full.')
                                ->searchable()
                                ->nullable()
                                ->visible($isServerBackup),

                            TextInput::make('local_destination_path')
                                ->label('Destination path')
                                ->maxLength(1024)
                                ->placeholder('/var/lib/pelican/local-backups/')
                                ->helperText('A directory (end with /) or a full file path inside the panel container.')
                                ->visible($isCustomPath)
                                ->required(fn (Get $get): bool => $isCustomPath($get) && $usesLocal($get)),
                        ])
                        ->columns(2)
                        ->columnSpanFull(),
                ],
            ],
            [
                'label' => 'Schedule',
                'icon' => 'heroicon-o-clock',
                'description' => 'When it runs',
                'schema' => [
                    Select::make('schedule_preset')
                        ->label('How often')
                        ->options(BackupMigrationSchedule::cronPresets())
                        ->default('0 */4 * * *')
                        ->dehydrated(false)
                        ->live()
                        ->afterStateHydrated(function (Select $component, Get $get): void {
                            $component->state(BackupMigrationSchedule::matchingPreset($get('cron_expression')));
                        })
                        ->afterStateUpdated(function (?string $state, Set $set): void {
                            if ($state !== null && $state !== 'custom') {
                                $set('cron_expression', $state);
                            }
                        }),

                    TextInput::make('cron_expression')
                        ->label('Cron expression')
                        ->default('0 */4 * * *')
                        ->required()
                        ->live(debounce: 400)
                        ->afterStateUpdated(function (?string $state, Set $set): void {
                            $set('schedule_preset', BackupMigrationSchedule::matchingPreset($state));
                        })
                        ->helperText(fn (Get $get): string => BackupMigrationSchedule::describeCron($get('cron_expression')))
                        ->rules([
                            fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                                if (!is_string($value) || !CronExpression::isValidExpression(trim($value))) {
                                    $fail('Invalid cron expression.');
                                }
                            },
                        ]),

                    Text::make(function (Get $get): HtmlString {
                        $runs = BackupMigrationSchedule::upcomingRuns($get('cron_expression'), 3);
                        if ($runs === []) {
                            return new HtmlString('<span style="opacity:.7">Enter a valid cron expression (minute hour day month weekday) to preview run times.</span>');
                        }

                        $items = array_map(
                            static fn ($date): string => '<li>' . e($date->format('D j M, H:i')) . ' <span style="opacity:.6">(' . e($date->diffForHumans()) . ')</span></li>',
                            $runs
                        );

                        return new HtmlString('<div style="font-size:.875rem"><strong>Next runs</strong><ul style="margin-top:.25rem;padding-left:1.1rem;list-style:disc">' . implode('', $items) . '</ul></div>');
                    })->columnSpanFull(),
                ],
            ],
            [
                'label' => 'Options',
                'icon' => 'heroicon-o-adjustments-horizontal',
                'description' => 'Extra behaviour',
                'schema' => [
                    Toggle::make('is_active')
                        ->label('Enabled')
                        ->helperText('Run automatically on the schedule. You can still run it by hand when disabled.')
                        ->default(true),

                    Toggle::make('only_when_online')
                        ->label('Only when the server is online')
                        ->helperText('Skip the run if the server isn\'t running.')
                        ->default(false),

                    Toggle::make('dry_run')
                        ->label('Dry run only')
                        ->helperText('Simulate every run: nothing is uploaded, copied or deleted.')
                        ->default(false),

                    Toggle::make('delete_source_after_success')
                        ->label('Delete source after success')
                        ->helperText('Custom path mode only: remove the source .tar.gz once every target succeeds.')
                        ->visible($isCustomPath)
                        ->default(false),
                ],
            ],
        ];
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['server', 'latestRun']))
            ->poll(fn (): string => BackupScheduleRun::query()->whereIn('status', BackupScheduleRun::ACTIVE_STATUSES)->exists() ? '2s' : '30s')
            ->columns([
                TextColumn::make('name')
                    ->searchable()
                    ->sortable()
                    ->weight('semibold')
                    ->description(fn (BackupMigrationSchedule $record): string => $record->server?->name ?? 'Global'),

                TextColumn::make('mode')
                    ->label('Type')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => match ($state) {
                        BackupMigrationSchedule::MODE_SERVER_BACKUP => 'Game server',
                        default => 'Custom path',
                    })
                    ->icon(fn (?string $state): string => $state === BackupMigrationSchedule::MODE_SERVER_BACKUP ? 'heroicon-m-server-stack' : 'heroicon-m-folder')
                    ->color('gray'),

                TextColumn::make('target_mode')
                    ->label('Destination')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => match ($state) {
                        BackupMigrationSchedule::TARGET_S3_ONLY => 'S3',
                        BackupMigrationSchedule::TARGET_LOCAL_ONLY => 'Local',
                        default => 'S3 + Local',
                    })
                    ->color(fn (?string $state): string => match ($state) {
                        BackupMigrationSchedule::TARGET_S3_ONLY => 'info',
                        BackupMigrationSchedule::TARGET_LOCAL_ONLY => 'gray',
                        default => 'primary',
                    }),

                TextColumn::make('included_folders')
                    ->label('Folders')
                    ->badge()
                    ->placeholder('All')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('cron_expression')
                    ->label('Schedule')
                    ->formatStateUsing(fn (?string $state): string => BackupMigrationSchedule::describeCron($state))
                    ->description(fn (BackupMigrationSchedule $record): string => $record->cron_expression),

                TextColumn::make('next_run_at')
                    ->label('Next run')
                    ->state(fn (BackupMigrationSchedule $record) => $record->is_active
                        ? ($record->next_run_at ?? BackupMigrationSchedule::nextRunAt($record->cron_expression))
                        : null)
                    ->since()
                    ->dateTimeTooltip('Y-m-d H:i')
                    ->placeholder('Disabled'),

                ViewColumn::make('last_status')
                    ->label('Status')
                    ->view('backup-scheduler::progress-column')
                    ->tooltip(fn (BackupMigrationSchedule $record): ?string => $record->latestRun?->isActive()
                        ? null
                        : ($record->last_message ? Str::limit($record->last_message, 500) : null)),

                IconColumn::make('is_active')
                    ->label('Enabled')
                    ->boolean()
                    ->alignCenter(),
            ])
            ->recordActions([
                Action::make('progress')
                    ->label(fn (BackupMigrationSchedule $record): string => $record->latestRun?->isActive() ? 'Progress' : 'Last run')
                    ->icon('heroicon-o-chart-bar')
                    ->color(fn (BackupMigrationSchedule $record): string => $record->latestRun?->isActive() ? 'primary' : 'gray')
                    ->visible(fn (BackupMigrationSchedule $record): bool => $record->latestRun !== null)
                    ->modalHeading(fn (BackupMigrationSchedule $record): string => "Backup: {$record->name}")
                    ->modalContent(fn (BackupMigrationSchedule $record) => view('backup-scheduler::run-progress-modal', ['record' => $record]))
                    ->modalWidth(Width::Large)
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close'),

                LabeledActions::menu(ActionGroup::make([
                    Action::make('runNow')
                        ->label('Run now')
                        ->icon('heroicon-o-play')
                        ->color('success')
                        ->requiresConfirmation()
                        ->modalHeading(fn (BackupMigrationSchedule $record): string => "Run \"{$record->name}\" now?")
                        ->modalDescription('The backup runs in the background. You can follow its progress and close the window at any time.')
                        ->modalSubmitActionLabel('Start backup')
                        ->action(function (BackupMigrationSchedule $record, $livewire): void {
                            if (self::startRun($record, false) instanceof BackupScheduleRun) {
                                self::openProgress($livewire, $record);
                            }
                        }),

                    Action::make('dryRun')
                        ->label('Dry run')
                        ->icon('heroicon-o-beaker')
                        ->color('info')
                        ->action(function (BackupMigrationSchedule $record, $livewire): void {
                            if (self::startRun($record, true) instanceof BackupScheduleRun) {
                                self::openProgress($livewire, $record);
                            }
                        }),

                    Action::make('history')
                        ->label('History')
                        ->icon('heroicon-o-queue-list')
                        ->color('gray')
                        ->slideOver()
                        ->modalHeading(fn (BackupMigrationSchedule $record): string => "Run history: {$record->name}")
                        ->modalContent(fn (BackupMigrationSchedule $record) => view('backup-scheduler::run-history', ['record' => $record]))
                        ->modalSubmitAction(false)
                        ->modalCancelActionLabel('Close'),

                    EditAction::make(),
                    DeleteAction::make(),
                ])),
            ])
            ->toolbarActions([
                DeleteBulkAction::make(),
            ])
            ->emptyStateIcon('heroicon-o-archive-box')
            ->emptyStateHeading('No backup schedules yet')
            ->emptyStateDescription('Create a schedule to back up a game server or a folder to S3 and/or local storage.');
    }

    /**
     * Open the live progress modal for a schedule, replacing the action that started the run.
     */
    private static function openProgress(mixed $livewire, BackupMigrationSchedule $record): void
    {
        if (is_object($livewire) && method_exists($livewire, 'replaceMountedAction')) {
            $livewire->replaceMountedAction('progress', [], ['table' => true, 'recordKey' => (string) $record->getKey()]);
        }
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListBackupMigrationSchedules::route('/'),
            'create' => Pages\CreateBackupMigrationSchedule::route('/create'),
            'edit' => Pages\EditBackupMigrationSchedule::route('/{record}/edit'),
        ];
    }

    /**
     * @return array<int|string, string>
     */
    private static function backupHostOptions(?string $schema = null): array
    {
        if (!DbSchema::hasTable('backup_hosts')) {
            return [];
        }

        $query = DB::table('backup_hosts')->orderBy('id');
        if ($schema !== null) {
            $query->where('schema', $schema);
        }

        return $query->get()
            ->mapWithKeys(fn (object $row): array => [
                $row->id => (string) ($row->name ?? $row->bucket ?? "Backup Host #{$row->id}"),
            ])
            ->all();
    }

    /**
     * Start a schedule in the background and notify the user. Returns null if it could not start.
     */
    public static function startRun(BackupMigrationSchedule $record, bool $dryRun): ?BackupScheduleRun
    {
        try {
            $run = app(BackgroundRunner::class)->start($record, $dryRun, 'manual');
        } catch (Throwable $e) {
            Notification::make()
                ->title('Could not start backup')
                ->body($e->getMessage())
                ->danger()
                ->send();

            return null;
        }

        Notification::make()
            ->title($dryRun ? 'Dry run started' : 'Backup started')
            ->body("\"{$record->name}\" is running in the background.")
            ->success()
            ->send();

        return $run;
    }
}
