<?php

declare(strict_types=1);

namespace H2bit\S3Sync\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class InventorySourceCommand extends Command
{
    protected $signature = 's3-sync:inventory {--limit= : Maximum number of files to list}';

    protected $description = 'Safely list source media candidates without transferring or modifying files';

    public function handle(): int
    {
        $diskName = (string) config('s3-sync.source_disk', 'public');
        $limit = max(1, (int) ($this->option('limit') ?: config('s3-sync.inventory.max_files', 100)));
        $files = Storage::disk($diskName)->allFiles();
        sort($files, SORT_STRING);
        $total = count($files);

        $this->info("Source disk: {$diskName}");
        $this->line("Files found: {$total}; showing: " . min($total, $limit));

        foreach (array_slice($files, 0, $limit) as $path) {
            $size = Storage::disk($diskName)->size($path);
            $this->line($path . ' (' . $size . ' bytes)');
        }

        $this->comment('Dry run only: no files were copied, changed, or deleted.');

        return self::SUCCESS;
    }
}