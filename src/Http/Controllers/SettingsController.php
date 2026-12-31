<?php

declare(strict_types=1);

namespace H2bit\S3Sync\Http\Controllers;

use H2bit\S3Sync\Database\S3SyncSetting;
use H2bit\S3Sync\Jobs\RefreshGlobalFileCountsJob;
use H2bit\S3Sync\Jobs\SyncUnsyncedFilesJob;
use H2bit\S3Sync\Services\SyncManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class SettingsController
{
    public function __construct(private readonly SyncManager $syncManager)
    {
    }

    public function index(): View
    {
        $settings = S3SyncSetting::query()->first();
        $destinationConfigured = $this->destinationConfigured($settings);
        $files = [];
        $totalFiles = 0;
        $statusCounts = [];
        $globalFileCounts = null;
        $inventoryError = null;
        $maxFiles = max(1, (int) config('s3-sync.sync.max_listed_files', 5000));

        if ($destinationConfigured) {
            $countsKey = 's3-sync.global-counts.' . $settings->source_disk;
            $counts = Cache::get($countsKey);
            $globalFileCounts = is_array($counts) ? $counts : null;
            $countsAreStale = !is_array($counts)
                || !isset($counts['generated_at'])
                || (int) $counts['generated_at'] < now()->subMinutes(15)->timestamp;

            if ($countsAreStale) {
                $refreshLock = 's3-sync.global-counts.refreshing.' . $settings->source_disk;
                if (Cache::add($refreshLock, true, now()->addHours(2))) {
                    try {
                        RefreshGlobalFileCountsJob::dispatch($settings->source_disk);
                    } catch (\Throwable $exception) {
                        Cache::forget($refreshLock);
                        report($exception);
                    }
                }
            }

            try {
                $allFiles = $this->syncManager->inventory($settings, $maxFiles);
                $totalFiles = count($allFiles);
                $files = $allFiles;
                foreach (array_chunk($files, 25) as $chunkIndex => $chunk) {
                    $statuses = $this->syncManager->analyze($settings, array_column($chunk, 'path'));
                    foreach ($chunk as $index => $file) {
                        $files[$chunkIndex * 25 + $index] = [...$file, 'status' => $statuses[$index]['status'], 'remote_size' => $statuses[$index]['remote_size']];
                    }
                }
                foreach ($files as $file) {
                    $statusCounts[$file['status']] = ($statusCounts[$file['status']] ?? 0) + 1;
                }
            } catch (\Throwable $exception) {
                $files = [];
                $totalFiles = 0;
                $statusCounts = [];
                $inventoryError = 'Impossibile leggere o analizzare il bucket. Verifica adapter S3, endpoint, regione e credenziali; nessun file locale è stato modificato.';
            }
        }

        return view('s3-sync::settings', [
            'settings' => $settings,
            'trackedDisk' => config('s3-sync.tracked_disk', 'public'),
            'localDisks' => $this->availableLocalDisks(),
            'selectedSourceDisk' => $settings?->source_disk ?? config('s3-sync.tracked_disk', 'public'),
            'wrappedLocalDisk' => config('filesystems.disks.' . config('s3-sync.tracked_disk', 'public') . '.local_disk', config('s3-sync.local_disk', 'public')),
            'trackedDiskReady' => config('filesystems.disks.' . config('s3-sync.tracked_disk', 'public') . '.driver') === 's3-sync-local',
            'credentialsConfigured' => (bool) ($settings && ($settings->key || $settings->secret)),
            'destinationConfigured' => $destinationConfigured,
            'syncFiles' => $files,
            'syncTotalFiles' => $totalFiles,
            'syncStatusCounts' => $statusCounts,
            'syncGlobalFileCounts' => $globalFileCounts,
            'syncMaxListedFiles' => $maxFiles,
            'syncInventoryError' => $inventoryError,
            'syncAdapterAvailable' => class_exists(\League\Flysystem\AwsS3V3\PortableVisibilityConverter::class),
            ...$this->adminLayoutOptions(),
        ]);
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

    private function destinationConfigured(?S3SyncSetting $settings): bool
    {
        return (bool) ($settings
            && filled($settings->bucket)
            && filled($settings->region)
            && filled($settings->key)
            && filled($settings->secret)
            && $settings->source_disk === config('s3-sync.tracked_disk', 'public')
            && config('filesystems.disks.' . $settings->source_disk . '.driver') === 's3-sync-local'
            && config('filesystems.disks.' . $settings->source_disk . '.sync_disk') === $settings->source_disk
            && config('filesystems.disks.' . $settings->source_disk . '.wrapped_local_config.driver') === 'local'
            && class_exists(\League\Flysystem\AwsS3V3\PortableVisibilityConverter::class)
            && ($settings->endpoint === null || filter_var($settings->endpoint, FILTER_VALIDATE_URL)));
    }

    private function adminLayoutOptions(): array
    {
        $configured = trim((string) config('s3-sync.ui.layout', ''));
        if ($configured !== '') {
            return [
                'adminLayout' => view()->exists($configured) ? $configured : 's3-sync::layout',
                'contentSection' => (string) config('s3-sync.ui.content_section', 'content'),
                'stylesSection' => (string) config('s3-sync.ui.styles_section', 'styles'),
            ];
        }

        $candidates = [
            ['administrator.layouts.back', 'content', 'styles'],
            ['admin.layouts.app', 'content', 'styles'],
            ['admin.layouts.master', 'content', 'styles'],
            ['layouts.admin', 'content', 'styles'],
            ['layouts.backend', 'content', 'styles'],
            ['backend.layouts.app', 'content', 'styles'],
        ];

        foreach ($candidates as [$layout, $contentSection, $stylesSection]) {
            if (view()->exists($layout)) {
                return [
                    'adminLayout' => $layout,
                    'contentSection' => (string) config('s3-sync.ui.content_section', $contentSection),
                    'stylesSection' => (string) config('s3-sync.ui.styles_section', $stylesSection),
                ];
            }
        }

        return [
            'adminLayout' => 's3-sync::layout',
            'contentSection' => 'content',
            'stylesSection' => 'styles',
        ];
    }

    public function update(Request $request): RedirectResponse
    {
        $validator = Validator::make($request->all(), [
            'source_disk' => ['required', 'string', Rule::in(array_keys($this->availableLocalDisks()))],
            'driver' => ['required', Rule::in(['s3'])],
            'key' => ['nullable', 'string', 'max:8192'],
            'secret' => ['nullable', 'string', 'max:8192'],
            'region' => ['nullable', 'string', 'max:255'],
            'bucket' => ['nullable', 'string', 'max:255'],
            'endpoint' => ['nullable', 'url', 'max:2048'],
            'root' => ['nullable', 'string', 'max:1024'],
            'use_path_style_endpoint' => ['nullable', 'boolean'],
            'clear_credentials' => ['nullable', 'boolean'],
        ]);

        if ($validator->fails()) {
            return back()->withErrors($validator)->withInput($request->except(['key', 'secret']));
        }

        $data = $validator->validated();
        $settings = S3SyncSetting::query()->first() ?? new S3SyncSetting();
        $settings->fill([
            'source_disk' => $data['source_disk'],
            'driver' => $data['driver'],
            'region' => $data['region'] ?? null,
            'bucket' => $data['bucket'] ?? null,
            'endpoint' => $data['endpoint'] ?? null,
            'root' => $data['root'] ?? '',
            'use_path_style_endpoint' => $request->boolean('use_path_style_endpoint'),
        ]);

        if ($request->boolean('clear_credentials')) {
            $settings->key = null;
            $settings->secret = null;
        } else {
            if ($request->filled('key')) {
                $settings->key = $request->input('key');
            }
            if ($request->filled('secret')) {
                $settings->secret = $request->input('secret');
            }
        }

        $settings->save();

        return redirect()->route('s3-sync.settings.index')
            ->with('success', 'Configurazione S3 salvata.');
    }

    public function sync(Request $request): RedirectResponse
    {
        $settings = S3SyncSetting::query()->first();
        abort_unless($this->destinationConfigured($settings), 422, 'Completa e salva la configurazione S3 prima di avviare il sync.');

        $data = Validator::make($request->all(), [
            'files' => ['required', 'array', 'min:1', 'max:' . (int) config('s3-sync.sync.max_files_per_run', 25)],
            'files.*' => ['required', 'string', 'max:2048'],
            'confirm' => ['accepted'],
        ])->validate();

        $result = $this->syncManager->upload($settings, $data['files']);
        return redirect()->route('s3-sync.settings.index', ['tab' => 'sync'])
            ->with('sync_result', $result);
    }

    public function syncUnsynced(): RedirectResponse
    {
        $settings = S3SyncSetting::query()->first();
        abort_unless($this->destinationConfigured($settings), 422, 'Completa e salva la configurazione S3 prima di avviare il sync.');

        $operationId = (string) Str::uuid();
        Cache::put('s3-sync.bulk.' . $operationId, [
            'status' => 'queued', 'total' => 0, 'processed' => 0, 'uploaded' => 0, 'unchanged' => 0, 'failed' => 0,
        ], now()->addDay());
        SyncUnsyncedFilesJob::dispatch($settings->source_disk, $operationId);

        return redirect()->route('s3-sync.settings.index', ['tab' => 'sync', 'operation' => $operationId]);
    }

    public function syncProgress(string $operation): \Illuminate\Http\JsonResponse
    {
        abort_unless((bool) preg_match('/^[0-9a-f-]{36}$/i', $operation), 404);
        $progress = Cache::get('s3-sync.bulk.' . $operation);
        abort_unless(is_array($progress), 404);

        return response()->json($progress);
    }

    public function restore(Request $request): RedirectResponse
    {
        $settings = S3SyncSetting::query()->first();
        abort_unless($this->destinationConfigured($settings), 422, 'Completa e salva la configurazione S3 prima di avviare il ripristino.');

        $data = Validator::make($request->all(), [
            'files' => ['required', 'array', 'min:1', 'max:' . (int) config('s3-sync.sync.max_files_per_run', 25)],
            'files.*' => ['required', 'string', 'max:2048'],
            'confirm' => ['accepted'],
        ])->validate();

        $result = $this->syncManager->restore($settings, $data['files'], false);

        return redirect()->route('s3-sync.settings.index', ['tab' => 'sync'])
            ->with('restore_result', $result);
    }
}
