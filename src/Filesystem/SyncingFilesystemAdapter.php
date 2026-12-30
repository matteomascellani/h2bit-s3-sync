<?php

declare(strict_types=1);

namespace H2bit\S3Sync\Filesystem;

use H2bit\S3Sync\Database\S3SyncSetting;
use H2bit\S3Sync\Jobs\SyncFileJob;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Local serving disk that mirrors Laravel filesystem writes to the configured bucket.
 * Bucket failures never turn a successful local write into a failed media save.
 */
class SyncingFilesystemAdapter extends FilesystemAdapter
{
    public function put($path, $contents, $options = [])
    {
        $written = parent::put($path, $contents, $options);
        if ($written) {
            $this->syncPath((string) $path);
        }

        return $written;
    }

    public function writeStream($path, $resource, array $options = [])
    {
        $written = parent::writeStream($path, $resource, $options);
        if ($written) {
            $this->syncPath((string) $path);
        }

        return $written;
    }

    public function delete($paths)
    {
        $pathsToDelete = is_array($paths) ? $paths : [$paths];
        $deleted = parent::delete($paths);

        if ($deleted) {
            foreach ($pathsToDelete as $path) {
                if (is_string($path)) {
                    $this->deleteRemotePath($path);
                }
            }
        }

        return $deleted;
    }

    public function copy($from, $to)
    {
        $copied = parent::copy($from, $to);
        if ($copied) {
            $this->syncPath((string) $to);
        }

        return $copied;
    }

    public function move($from, $to)
    {
        $moved = parent::move($from, $to);
        if ($moved) {
            $this->syncPath((string) $to);
            $this->deleteRemotePath((string) $from);
        }

        return $moved;
    }

    public function deleteDirectory($directory)
    {
        $paths = [];
        foreach ($this->allFiles($directory) as $path) {
            $paths[] = $path;
        }

        $deleted = parent::deleteDirectory($directory);
        if ($deleted) {
            foreach ($paths as $path) {
                $this->deleteRemotePath($path);
            }
        }

        return $deleted;
    }

    public function __call($method, $parameters)
    {
        $result = parent::__call($method, $parameters);

        if (in_array($method, ['write', 'writeStream'], true) && isset($parameters[0]) && is_string($parameters[0])) {
            $this->syncPath($parameters[0]);
        }

        return $result;
    }

    private function syncPath(string $path): void
    {
        try {
            $settings = S3SyncSetting::query()->first();
            if ($settings && $settings->source_disk === ($this->config['sync_disk'] ?? null)) {
                SyncFileJob::dispatch($settings->source_disk, $path, 'upload');
            }
        } catch (Throwable) {
            Log::warning('S3 Sync could not mirror a local file; the local copy was kept.');
        }
    }

    private function deleteRemotePath(string $path): void
    {
        try {
            $settings = S3SyncSetting::query()->first();
            if ($settings && $settings->source_disk === ($this->config['sync_disk'] ?? null)) {
                SyncFileJob::dispatch($settings->source_disk, $path, 'delete');
            }
        } catch (Throwable) {
            Log::warning('S3 Sync could not mirror a local file deletion; the remote copy was kept.');
        }
    }
}