<?php

declare(strict_types=1);

namespace H2bit\S3Sync\Console;

use H2bit\S3Sync\Database\S3SyncSetting;
use H2bit\S3Sync\Services\SyncManager;
use Illuminate\Console\Command;

class RestoreCommand extends Command
{
    protected $signature = 's3-sync:restore {path? : Relative path of the object to restore} {--all : Restore the bounded set of objects found in the bucket} {--limit=5000 : Maximum bucket objects to list} {--overwrite : Replace an existing local file}';

    protected $description = 'Restore one object from the configured bucket to local storage';

    public function handle(SyncManager $sync): int
    {
        $settings = S3SyncSetting::query()->first();
        if (!$settings) {
            $this->error('Configure and save S3 Sync settings first.');
            return self::FAILURE;
        }

        $overwrite = (bool) $this->option('overwrite');
        if ($this->option('all')) {
            if ($this->argument('path')) {
                $this->error('Choose one file path or --all, not both.');
                return self::FAILURE;
            }
            if ($overwrite && !$this->confirm('Overwrite differing local files for every bucket object in the bounded inventory?')) {
                return self::SUCCESS;
            }
            $paths = array_column($sync->inventory($settings, max(1, (int) $this->option('limit'))), 'path');
        } elseif ($this->argument('path')) {
            $path = (string) $this->argument('path');
            if ($overwrite && !$this->confirm("Replace the existing local file {$path}?")) {
                return self::SUCCESS;
            }
            $paths = [$path];
        } else {
            $this->error('Provide a relative file path or use --all.');
            return self::FAILURE;
        }

        $result = $sync->restore($settings, $paths, $overwrite);
        $this->line("Restored: {$result['restored']}; unchanged: {$result['unchanged']}; skipped: {$result['skipped']}; failed: {$result['failed']}");

        return $result['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
