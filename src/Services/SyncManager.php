<?php

declare(strict_types=1);

namespace H2bit\S3Sync\Services;

use H2bit\S3Sync\Database\S3SyncFile;
use H2bit\S3Sync\Database\S3SyncSetting;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\FileAttributes;
use RuntimeException;

class SyncManager
{
    public function localDisk(S3SyncSetting $settings): FilesystemAdapter
    {
        $diskConfig = config('filesystems.disks.' . $settings->source_disk, []);
        $driver = $diskConfig['driver'] ?? null;
        $localDiskName = $driver === 's3-sync-local' ? ($diskConfig['local_disk'] ?? null) : null;
        $underlyingConfig = $driver === 's3-sync-local'
            ? ($diskConfig['wrapped_local_config'] ?? config('s3-sync.wrapped_local_config', []))
            : $diskConfig;

        if ($driver !== 's3-sync-local'
            || ($diskConfig['sync_disk'] ?? null) !== $settings->source_disk
            || ($underlyingConfig['driver'] ?? null) !== 'local') {
            throw new RuntimeException('The tracked source disk configuration does not match S3 Sync settings.');
        }

        $disk = Storage::disk($settings->source_disk);
        if (!$disk instanceof FilesystemAdapter) {
            throw new RuntimeException('The tracked source disk did not resolve to a Laravel filesystem adapter.');
        }

        return $disk;
    }

    public function destinationDisk(S3SyncSetting $settings): FilesystemAdapter
    {
        if (!$settings->bucket || !$settings->region || !$settings->key || !$settings->secret) {
            throw new RuntimeException('S3 Sync destination settings are incomplete.');
        }

        if (!class_exists(\League\Flysystem\AwsS3V3\PortableVisibilityConverter::class)) {
            throw new RuntimeException('Install league/flysystem-aws-s3-v3 to enable S3 transfers.');
        }

        $destinationConfig = config('filesystems.disks.' . $settings->driver, []);
        if (!is_array($destinationConfig) || ($destinationConfig['driver'] ?? null) !== 's3') {
            throw new RuntimeException('The configured S3 destination disk is unavailable.');
        }

        $destinationConfig = array_replace($destinationConfig, [
            'key' => $settings->key,
            'secret' => $settings->secret,
            'region' => $settings->region,
            'bucket' => $settings->bucket,
            'endpoint' => $settings->endpoint,
            'use_path_style_endpoint' => $settings->use_path_style_endpoint,
            'throw' => true,
        ]);

        $disk = Storage::build($destinationConfig);
        if (!$disk instanceof FilesystemAdapter) {
            throw new RuntimeException('The configured S3 disk did not resolve to a Laravel filesystem adapter.');
        }

        return $disk;
    }

    public function localFiles(S3SyncSetting $settings, int $limit = 5000): array
    {
        $disk = $this->localDisk($settings);
        if ($limit < 1) {
            return [];
        }
        $files = [];

        foreach ($disk->getDriver()->listContents('', true) as $entry) {
            if (!$entry->isFile()) {
                continue;
            }
            $files[] = ['path' => $entry->path(), 'size' => $entry instanceof FileAttributes ? ($entry->fileSize() ?? 0) : 0];
            if (count($files) >= $limit) {
                break;
            }
        }

        usort($files, static fn (array $a, array $b): int => strcmp($a['path'], $b['path']));

        return $files;
    }

    public function inventory(S3SyncSetting $settings, int $limit = 5000): array
    {
        $files = [];
        foreach ($this->localFiles($settings, $limit) as $file) {
            $files[$file['path']] = $file;
        }

        $remote = $this->destinationDisk($settings);
        $prefix = trim((string) $settings->root, '/');
        foreach ($remote->getDriver()->listContents($prefix, true) as $entry) {
            if (!$entry->isFile()) {
                continue;
            }
            $remotePath = $entry->path();
            if ($prefix !== '' && !str_starts_with($remotePath, $prefix . '/')) {
                continue;
            }
            $path = $prefix === '' ? $remotePath : ltrim(substr($remotePath, strlen($prefix)), '/');
            if ($path === '' || in_array('..', explode('/', $path), true)) {
                continue;
            }
            if (!isset($files[$path])) {
                $files[$path] = ['path' => $path, 'size' => null];
            }
            $files[$path]['remote_size'] = $entry instanceof FileAttributes ? ($entry->fileSize() ?? 0) : 0;
            if (count($files) >= $limit) {
                break;
            }
        }

        ksort($files, SORT_STRING);
        $inventory = array_values($files);
        usort($inventory, static fn (array $left, array $right): int => strcmp($left['path'], $right['path']));

        return array_slice($inventory, 0, max(0, $limit));
    }

    /** @return array{local: int, bucket: int} */
    public function globalFileCounts(S3SyncSetting $settings): array
    {
        $localCount = 0;
        foreach ($this->localDisk($settings)->getDriver()->listContents('', true) as $entry) {
            if ($entry->isFile()) {
                $localCount++;
            }
        }

        $bucketCount = 0;
        $prefix = trim((string) $settings->root, '/');
        foreach ($this->destinationDisk($settings)->getDriver()->listContents($prefix, true) as $entry) {
            if (!$entry->isFile()) {
                continue;
            }

            $path = $entry->path();
            if ($prefix !== '' && !str_starts_with($path, $prefix . '/')) {
                continue;
            }

            $relativePath = $prefix === '' ? $path : ltrim(substr($path, strlen($prefix)), '/');
            if ($relativePath !== '' && !in_array('..', explode('/', $relativePath), true)) {
                $bucketCount++;
            }
        }

        return ['local' => $localCount, 'bucket' => $bucketCount];
    }

    public function analyze(S3SyncSetting $settings, array $paths): array
    {
        $local = $this->localDisk($settings);
        $remote = $this->destinationDisk($settings);
        $results = [];
        $prefix = trim((string) $settings->root, '/');

        foreach ($paths as $path) {
            $localExists = $local->exists($path) && !$local->directoryExists($path);
            $target = $this->targetPath($prefix, $path);
            $remoteExists = $remote->exists($target);
            $baseline = S3SyncFile::query()
                ->where('source_disk', $settings->source_disk)
                ->where('path', $path)
                ->value('last_synced_hash');
            $localHash = $localExists ? $this->hash($local, $path) : null;
            $remoteHash = $remoteExists ? $this->hash($remote, $target) : null;

            $status = match (true) {
                !$localExists && !$remoteExists => 'missing_both',
                !$localExists => 'remote_only',
                !$remoteExists => 'local_only',
                hash_equals((string) $localHash, (string) $remoteHash) => 'synced',
                $baseline && hash_equals((string) $localHash, (string) $baseline) => 'remote_changed',
                $baseline && hash_equals((string) $remoteHash, (string) $baseline) => 'local_changed',
                default => 'different',
            };

            $results[] = [
                'path' => $path,
                'status' => $status,
                'local_size' => $localExists ? $local->size($path) : null,
                'remote_size' => $remoteExists ? $remote->size($target) : null,
                'local_hash' => $localHash,
                'remote_hash' => $remoteHash,
            ];
        }

        return $results;
    }

    /** @return array{uploaded: int, unchanged: int, failed: int, errors: array<int, array{path: string, message: string}>} */
    public function syncBulkChunk(S3SyncSetting $settings, array $paths): array
    {
        $local = $this->localDisk($settings);
        $remote = $this->destinationDisk($settings);
        $prefix = trim((string) $settings->root, '/');
        $baselines = S3SyncFile::query()
            ->where('source_disk', $settings->source_disk)
            ->whereIn('path', $paths)
            ->get(['path', 'last_synced_hash', 'local_size', 'local_last_modified'])
            ->keyBy('path');

        $pending = [];
        $unchanged = 0;
        foreach ($paths as $path) {
            $baseline = $baselines->get($path);
            if (!$local->exists($path) || $local->directoryExists($path)) {
                $pending[] = $path;
                continue;
            }

            try {
                $size = $local->size($path);
                $lastModified = $local->lastModified($path);
                if ($baseline && $baseline->last_synced_hash
                    && $baseline->local_size !== null && $baseline->local_last_modified !== null
                    && (int) $baseline->local_size === $size
                    && (int) $baseline->local_last_modified === $lastModified) {
                    if ($remote->exists($this->targetPath($prefix, $path))) {
                        $unchanged++;
                        continue;
                    }
                }

                // Backfill old manifest rows, but only skip when the remote object exists.
                if ($baseline && $baseline->last_synced_hash
                    && ($baseline->local_size === null || $baseline->local_last_modified === null)
                    && hash_equals((string) $baseline->last_synced_hash, $this->hash($local, $path))) {
                    if ($remote->exists($this->targetPath($prefix, $path))) {
                        $this->recordSynced($settings, $path, (string) $baseline->last_synced_hash);
                        $unchanged++;
                        continue;
                    }
                }
            } catch (\Throwable) {
                // If metadata is unavailable, fall back to content comparison/upload.
            }

            $pending[] = $path;
        }

        $result = $pending === []
            ? ['uploaded' => 0, 'unchanged' => 0, 'failed' => 0, 'errors' => []]
            : $this->upload($settings, $pending, true);

        $summary = [
            'uploaded' => $result['uploaded'],
            'unchanged' => $unchanged + $result['unchanged'],
            'failed' => $result['failed'],
        ];

        if ($result['errors'] !== []) {
            $summary['errors'] = $result['errors'];
        }

        return $summary;
    }

    public function analyzeInventory(S3SyncSetting $settings, int $limit = 5000): array
    {
        return $this->analyze($settings, array_column($this->inventory($settings, $limit), 'path'));
    }

    public function upload(S3SyncSetting $settings, array $paths, bool $overwrite = true): array
    {
        $local = $this->localDisk($settings);
        $remote = $this->destinationDisk($settings);
        $result = ['uploaded' => 0, 'unchanged' => 0, 'failed' => 0, 'errors' => []];
        $prefix = trim((string) $settings->root, '/');

        foreach ($this->safePaths($paths) as $path) {
            if (!$local->exists($path) || $local->directoryExists($path)) {
                $result['failed']++;
                $result['errors'][] = ['path' => $path, 'message' => 'File does not exist on the configured local disk.'];
                continue;
            }

            try {
                $target = $this->targetPath($prefix, $path);
                $localHash = $this->hash($local, $path);
                if ($remote->exists($target) && hash_equals($localHash, $this->hash($remote, $target))) {
                    $this->recordSynced($settings, $path, $localHash);
                    $result['unchanged']++;
                    continue;
                }
                if (!$overwrite && $remote->exists($target)) {
                    $result['failed']++;
                    continue;
                }

                $stream = $local->readStream($path);
                if (!is_resource($stream)) {
                    $result['failed']++;
                    $result['errors'][] = ['path' => $path, 'message' => 'Could not open the local file for reading.'];
                    continue;
                }
                try {
                    $remote->writeStream($target, $stream);
                } finally {
                    fclose($stream);
                }

                $this->recordSynced($settings, $path, $this->hash($local, $path));
                $result['uploaded']++;
            } catch (\Throwable $exception) {
                $result['failed']++;
                $result['errors'][] = [
                    'path' => $path,
                    'message' => $this->safeTransferError($exception, $settings),
                ];
            }
        }

        return $result;
    }

    private function safeTransferError(\Throwable $exception, S3SyncSetting $settings): string
    {
        $message = trim($exception->getMessage());
        foreach ([$settings->key, $settings->secret] as $credential) {
            if (is_string($credential) && $credential !== '') {
                $message = str_replace($credential, '[redacted]', $message);
            }
        }

        // Do not render URL query parameters or userinfo from provider exceptions.
        $message = preg_replace('/(https?:\/\/)[^\s"\']+/i', '$1[redacted-url]', $message) ?? $message;
        $message = preg_replace('/\s+/', ' ', $message);

        return mb_substr($message !== '' ? $message : $exception::class, 0, 500);
    }

    public function restore(S3SyncSetting $settings, array $paths, bool $overwrite = false): array
    {
        $local = $this->localDisk($settings);
        $remote = $this->destinationDisk($settings);
        $result = ['restored' => 0, 'unchanged' => 0, 'skipped' => 0, 'failed' => 0];
        $prefix = trim((string) $settings->root, '/');

        foreach ($this->safePaths($paths) as $path) {
            $target = $this->targetPath($prefix, $path);
            if (!$remote->exists($target)) {
                $result['failed']++;
                continue;
            }

            try {
                if ($local->exists($path)) {
                    if (hash_equals($this->hash($local, $path), $this->hash($remote, $target))) {
                        $this->recordSynced($settings, $path, $this->hash($local, $path));
                        $result['unchanged']++;
                        continue;
                    }
                    if (!$overwrite) {
                        $result['skipped']++;
                        continue;
                    }
                }

                $stream = $remote->readStream($target);
                if (!is_resource($stream)) {
                    $result['failed']++;
                    continue;
                }
                try {
                    $local->writeStream($path, $stream);
                } finally {
                    fclose($stream);
                }

                $this->recordSynced($settings, $path, $this->hash($local, $path));
                $result['restored']++;
            } catch (\Throwable $exception) {
                $result['failed']++;
            }
        }

        return $result;
    }

    /**
     * Call only after the host application's authorized business flow deleted this local file.
     * Inventory differences never call this method automatically.
     */
    public function deleteRemoteAfterAuthorizedLocalDelete(S3SyncSetting $settings, string $path): bool
    {
        $path = $this->safePaths([$path])[0] ?? null;
        if ($path === null) {
            return false;
        }

        $remote = $this->destinationDisk($settings);
        $target = $this->targetPath(trim((string) $settings->root, '/'), $path);
        if ($remote->exists($target)) {
            $remote->delete($target);
        }

        S3SyncFile::query()
            ->where('source_disk', $settings->source_disk)
            ->where('path', $path)
            ->delete();

        return true;
    }

    public function deleteLocalAndRemote(S3SyncSetting $settings, string $path): bool
    {
        $path = $this->safePaths([$path])[0] ?? null;
        if ($path === null) {
            return false;
        }

        $local = $this->localDisk($settings);
        $remote = $this->destinationDisk($settings);
        if (!$local->exists($path) || !$local->delete($path)) {
            return false;
        }

        $target = $this->targetPath(trim((string) $settings->root, '/'), $path);
        if ($remote->exists($target)) {
            $remote->delete($target);
        }
        S3SyncFile::query()->where('source_disk', $settings->source_disk)->where('path', $path)->delete();

        return true;
    }

    private function recordSynced(S3SyncSetting $settings, string $path, string $hash): void
    {
        $local = $this->localDisk($settings);
        $localSize = $local->exists($path) && !$local->directoryExists($path) ? $local->size($path) : null;
        $localLastModified = $localSize === null ? null : $local->lastModified($path);

        S3SyncFile::query()->updateOrCreate(
            ['source_disk' => $settings->source_disk, 'path' => $path],
            [
                'last_synced_hash' => $hash,
                'last_synced_at' => now(),
                'local_size' => $localSize,
                'local_last_modified' => $localLastModified,
            ]
        );
    }

    private function hash(FilesystemAdapter $disk, string $path): string
    {
        $stream = $disk->readStream($path);
        if (!is_resource($stream)) {
            throw new RuntimeException('Unable to read media stream.');
        }
        try {
            $context = hash_init('sha256');
            hash_update_stream($context, $stream);
            return hash_final($context);
        } finally {
            fclose($stream);
        }
    }

    private function safePaths(array $paths): array
    {
        $safe = [];
        foreach ($paths as $path) {
            if (!is_string($path)) {
                continue;
            }
            $path = str_replace('\\', '/', $path);
            if ($path === '' || str_starts_with($path, '/') || in_array('..', explode('/', $path), true)) {
                continue;
            }
            $safe[] = $path;
        }
        return array_values(array_unique($safe));
    }

    private function targetPath(string $prefix, string $path): string
    {
        return $prefix === '' ? $path : $prefix . '/' . $path;
    }
}
