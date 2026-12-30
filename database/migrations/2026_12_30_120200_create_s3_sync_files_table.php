<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('s3_sync_files')) {
            return;
        }

        Schema::create('s3_sync_files', function (Blueprint $table): void {
            $table->id();
            $table->string('source_disk');
            $table->string('path', 2048);
            $table->string('last_synced_hash', 64)->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamps();
            $table->unique(['source_disk', 'path'], 's3_sync_files_disk_path_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('s3_sync_files');
    }
};
