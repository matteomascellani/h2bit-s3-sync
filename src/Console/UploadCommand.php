<?php

declare(strict_types=1);

namespace H2bit\S3Sync\Console;

use H2bit\S3Sync\Database\S3SyncSetting;
use H2bit\S3Sync\Services\SyncManager;
use Illuminate\Console\Command;

class UploadCommand extends Command
{
    protected $signature = 's3-sync:upload {path? : Relative path of one local file} {--all : Upload all local files}';

    protected $description = 'Upload one local file or all local files to the configured S3 bucket';

    public function handle(SyncManager $sync): int
    {
        $settings = S3SyncSetting::query()->first();
        if (!$settings) {
            $this->error('Configure and save S3 Sync settings first.');
            return self::FAILURE;
        }

        if ($this->option('all')) {
            if ($this->argument('path')) {
                $this->error('Choose one file path or --all, not both.');
                return self::FAILURE;
            }
            if (!$this->confirm('Upload all files from local disk ' . $settings->source_disk . '? Existing remote files with different content will be overwritten.')) {
                return self::SUCCESS;
            }
            $paths = array_column($sync->localFiles($settings, PHP_INT_MAX), 'path');
        } elseif ($this->argument('path')) {
            $paths = [(string) $this->argument('path')];
        } else {
            $this->error('Provide a relative file path or use --all.');
            return self::FAILURE;
        }

        $result = $sync->upload($settings, $paths, true);
        $this->line("Uploaded: {$result['uploaded']}; unchanged: {$result['unchanged']}; failed: {$result['failed']}");

        return $result['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
