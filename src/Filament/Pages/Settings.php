<?php

declare(strict_types=1);

namespace H2bit\S3Sync\Filament\Pages;

use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use H2bit\S3Sync\Database\S3SyncSetting;
use H2bit\S3Sync\Jobs\SyncUnsyncedFilesJob;
use H2bit\S3Sync\Services\SyncManager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Livewire\Attributes\Url;

class Settings extends Page implements HasForms
{
    use InteractsWithForms;

    protected static ?string $navigationIcon = 'heroicon-o-cloud-arrow-up';

    protected static ?string $navigationLabel = 'S3 Sync';

    protected static ?string $title = 'S3 Sync settings';

    protected static string $view = 's3-sync-filament::settings';

    protected static ?string $slug = 's3-sync-settings';

    protected static ?string $navigationGroup = 'Settings';

    #[Url]
    public string $tab = 'settings';

    public ?array $data = [];

    public bool $credentialsConfigured = false;

    public string $trackedDisk = 'public';

    public ?string $wrappedLocalDisk = null;

    public bool $trackedDiskReady = false;

    public bool $destinationConfigured = false;

    public array $syncFiles = [];

    public int $syncTotalFiles = 0;

    public array $selectedPaths = [];

    public array $syncResult = [];

    public ?string $bulkOperationId = null;

    public static function getNavigationGroup(): ?string
    {
        return (string) config('s3-sync.filament.navigation_group', 'Settings');
    }

    public static function canAccess(): bool
    {
        $user = auth()->user();
        if (!$user) {
            return false;
        }

        $role = trim((string) config('s3-sync.authorization.role', ''));
        if ($role !== '') {
            if (method_exists($user, 'roles')) {
                foreach ($user->roles as $assignedRole) {
                    if (isset($assignedRole->name) && strcasecmp((string) $assignedRole->name, $role) === 0) {
                        return true;
                    }
                }
            }

            return method_exists($user, 'hasRole') && (bool) $user->hasRole($role);
        }

        return Schema::hasTable('s3_sync_authorized_users') && DB::table('s3_sync_authorized_users')
            ->where('user_id', (string) $user->getAuthIdentifier())
            ->exists();
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);

        $settings = S3SyncSetting::query()->first();
        $this->trackedDisk = (string) config('s3-sync.tracked_disk', 'public');
        $this->wrappedLocalDisk = config('filesystems.disks.' . $this->trackedDisk . '.local_disk');
        $this->trackedDiskReady = config('filesystems.disks.' . $this->trackedDisk . '.driver') === 's3-sync-local';
        $this->credentialsConfigured = (bool) ($settings && ($settings->key || $settings->secret));
        $this->destinationConfigured = $this->isDestinationConfigured($settings);
        if ($this->destinationConfigured) {
            try {
                $this->syncFiles = app(SyncManager::class)->inventory($settings, (int) config('s3-sync.sync.max_listed_files', 5000));
                $this->syncTotalFiles = count($this->syncFiles);
                $statuses = [];
                foreach (array_chunk($this->syncFiles, 25) as $chunk) {
                    foreach (app(SyncManager::class)->analyze($settings, array_column($chunk, 'path')) as $status) {
                        $statuses[$status['path']] = $status;
                    }
                }
                $manifest = \H2bit\S3Sync\Database\S3SyncFile::query()
                    ->where('source_disk', $settings->source_disk)
                    ->get(['path', 'last_common_sha256'])
                    ->keyBy('path');
                foreach ($this->syncFiles as $index => $file) {
                    $this->syncFiles[$index]['status'] = $statuses[$file['path']]['status'] ?? 'unknown';
                    $this->syncFiles[$index]['remote_size'] = $statuses[$file['path']]['remote_size'] ?? null;
                    $file['baseline_sha256'] = $manifest->get($file['path'])?->last_common_sha256;
                }
                unset($file);
                foreach ($this->syncFiles as &$file) {
                    if ($file['status'] !== 'different' || !$file['baseline_sha256']) {
                        continue;
                    }
                    $localHash = $statuses[$file['path']]['local_sha256'] ?? null;
                    $remoteHash = $statuses[$file['path']]['remote_sha256'] ?? null;
                    if ($localHash === $file['baseline_sha256'] && $remoteHash !== $file['baseline_sha256']) {
                        $file['status'] = 'remote_changed';
                    } elseif ($remoteHash === $file['baseline_sha256'] && $localHash !== $file['baseline_sha256']) {
                        $file['status'] = 'local_changed';
                    }
                }
                unset($file);
            } catch (\Throwable $exception) {
                $this->syncFiles = [];
                $this->syncTotalFiles = 0;
            }
        }
        $this->form->fill([
            'source_disk' => $settings?->source_disk ?? $this->trackedDisk,
            'driver' => $settings?->driver ?? 's3',
            'region' => $settings?->region,
            'bucket' => $settings?->bucket,
            'endpoint' => $settings?->endpoint,
            'root' => $settings?->root ?? '',
            'use_path_style_endpoint' => $settings?->use_path_style_endpoint ?? false,
        ]);
    }

    public function form(Form $form): Form
    {
        return $form
            ->schema([
                Select::make('source_disk')
                    ->label('Local disk to synchronize')
                    ->options($this->availableLocalDisks())
                    ->required(),
                TextInput::make('region')->label('Region'),
                TextInput::make('bucket')->label('Bucket'),
                TextInput::make('endpoint')->label('Endpoint')->url(),
                TextInput::make('root')
                    ->label('Destination prefix')
                    ->autocomplete('off'),
                TextInput::make('key')
                    ->label('Access key')
                    ->password()
                    ->autocomplete('new-password')
                    ->revealable()
                    ->dehydrated(fn ($state): bool => filled($state))
                    ->helperText(fn (): string => $this->credentialsConfigured
                        ? 'Already configured; leave blank to keep the current value.'
                        : 'Enter an access key.'),
                TextInput::make('secret')
                    ->label('Secret key')
                    ->password()
                    ->autocomplete('new-password')
                    ->revealable()
                    ->dehydrated(fn ($state): bool => filled($state))
                    ->helperText(fn (): string => $this->credentialsConfigured
                        ? 'Already configured; leave blank to keep the current value.'
                        : 'Enter a secret key.'),
                Checkbox::make('use_path_style_endpoint')->label('Use path-style endpoint'),
                Checkbox::make('clear_credentials')
                    ->label('Remove stored credentials')
                    ->visible(fn (): bool => $this->credentialsConfigured),
            ])
            ->statePath('data');
    }

    private function availableLocalDisks(): array
    {
        $available = [];
        foreach (config('filesystems.disks', []) as $name => $diskConfig) {
            if (!is_array($diskConfig)) {
                continue;
            }

            $wrappedConfig = $diskConfig['wrapped_local_config'] ?? null;
            if (($diskConfig['driver'] ?? null) === 'local'
                || (($diskConfig['driver'] ?? null) === 's3-sync-local'
                    && is_array($wrappedConfig)
                    && ($wrappedConfig['driver'] ?? null) === 'local')) {
                $available[$name] = $name;
            }
        }

        return $available;
    }

    public function save(): void
    {
        abort_unless(static::canAccess(), 403);

        $data = $this->form->getState();
        $settings = S3SyncSetting::query()->first() ?? new S3SyncSetting();
        $settings->fill([
            'source_disk' => $data['source_disk'],
            // S3 is currently the only supported destination driver. Keep the
            // fallback because this field is not exposed in the Filament form.
            'driver' => $data['driver'] ?? 's3',
            'region' => $data['region'] ?? null,
            'bucket' => $data['bucket'] ?? null,
            'endpoint' => $data['endpoint'] ?? null,
            'root' => $data['root'] ?? '',
            'use_path_style_endpoint' => (bool) ($data['use_path_style_endpoint'] ?? false),
        ]);

        if ($data['clear_credentials'] ?? false) {
            $settings->key = null;
            $settings->secret = null;
        } else {
            if (!empty($data['key'])) {
                $settings->key = $data['key'];
            }
            if (!empty($data['secret'])) {
                $settings->secret = $data['secret'];
            }
        }

        $settings->save();
        $this->data['key'] = null;
        $this->data['secret'] = null;
        $this->credentialsConfigured = (bool) ($settings->key || $settings->secret);
        $this->form->fill($this->data);
        $this->redirect(static::getUrl());

        Notification::make()
            ->title('S3 Sync settings saved')
            ->body('Settings saved. Refresh the page to load the sync inventory.')
            ->success()
            ->send();
    }

    public function uploadSelected(): void
    {
        abort_unless(static::canAccess(), 403);
        $settings = S3SyncSetting::query()->first();
        abort_unless($this->isDestinationConfigured($settings), 422);
        $paths = $this->validatedSelectedPaths($settings);
        $this->syncResult = app(SyncManager::class)->upload($settings, $paths, true);
        Notification::make()->title('Upload completed')->body('Review the per-file results below.')->success()->send();
    }

    public function uploadAll(): void
    {
        abort_unless(static::canAccess(), 403);
        $settings = S3SyncSetting::query()->first();
        abort_unless($this->isDestinationConfigured($settings), 422);
        $paths = array_column(app(SyncManager::class)->localFiles($settings, (int) config('s3-sync.sync.max_listed_files', 5000)), 'path');
        abort_if(count($paths) < 1, 422, 'No local files were found.');
        $this->syncResult = app(SyncManager::class)->upload($settings, $paths, true);
        Notification::make()->title('Local inventory upload completed')->success()->send();
    }

    public function syncUnsynced(): void
    {
        abort_unless(static::canAccess(), 403);
        $settings = S3SyncSetting::query()->first();
        abort_unless($this->isDestinationConfigured($settings), 422);

        $this->bulkOperationId = (string) Str::uuid();
        Cache::put('s3-sync.bulk.' . $this->bulkOperationId, [
            'status' => 'queued', 'total' => 0, 'processed' => 0, 'uploaded' => 0, 'unchanged' => 0, 'failed' => 0, 'errors' => [],
        ], now()->addDay());
        SyncUnsyncedFilesJob::dispatch($settings->source_disk, $this->bulkOperationId);
    }

    public function restoreSelected(): void
    {
        abort_unless(static::canAccess(), 403);
        $settings = S3SyncSetting::query()->first();
        abort_unless($this->isDestinationConfigured($settings), 422);
        $paths = $this->validatedSelectedPaths($settings);
        $this->syncResult = app(SyncManager::class)->restore($settings, $paths, false);
        Notification::make()->title('Restore completed')->body('Existing differing local files were skipped.')->success()->send();
    }

    private function validatedSelectedPaths(S3SyncSetting $settings): array
    {
        $available = array_column(app(SyncManager::class)->inventory($settings, (int) config('s3-sync.sync.max_listed_files', 5000)), 'path');
        $paths = array_values(array_intersect($available, $this->selectedPaths));
        abort_if(count($paths) < 1 || count($paths) > (int) config('s3-sync.sync.max_files_per_run', 25), 422);
        return $paths;
    }

    private function isDestinationConfigured(?S3SyncSetting $settings): bool
    {
        return (bool) ($settings
            && filled($settings->bucket)
            && filled($settings->region)
            && filled($settings->key)
            && filled($settings->secret)
            && $settings->source_disk === $this->trackedDisk
            && $this->trackedDiskReady
            && config('filesystems.disks.' . $settings->source_disk . '.wrapped_local_config.driver') === 'local'
            && class_exists(\League\Flysystem\AwsS3V3\PortableVisibilityConverter::class));
    }

}
