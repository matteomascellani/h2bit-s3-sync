<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('s3_sync_files')) {
            return;
        }

        $hasLocalSize = Schema::hasColumn('s3_sync_files', 'local_size');
        $hasLocalLastModified = Schema::hasColumn('s3_sync_files', 'local_last_modified');

        if (!$hasLocalSize || !$hasLocalLastModified) {
            Schema::table('s3_sync_files', function (Blueprint $table) use ($hasLocalSize, $hasLocalLastModified): void {
            if (!$hasLocalSize) {
                $table->unsignedBigInteger('local_size')->nullable();
            }
            if (!$hasLocalLastModified) {
                $table->unsignedBigInteger('local_last_modified')->nullable();
            }
            });
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('s3_sync_files')) {
            return;
        }

        $hasLocalSize = Schema::hasColumn('s3_sync_files', 'local_size');
        $hasLocalLastModified = Schema::hasColumn('s3_sync_files', 'local_last_modified');

        if ($hasLocalSize || $hasLocalLastModified) {
            Schema::table('s3_sync_files', function (Blueprint $table) use ($hasLocalSize, $hasLocalLastModified): void {
            if ($hasLocalSize) {
                $table->dropColumn('local_size');
            }
            if ($hasLocalLastModified) {
                $table->dropColumn('local_last_modified');
            }
            });
        }
    }
};
