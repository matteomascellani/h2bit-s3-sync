<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('s3_sync_settings')) {
            Schema::create('s3_sync_settings', function (Blueprint $table): void {
                $table->id();
                $table->string('source_disk')->default('public');
                $table->string('driver')->default('s3');
                $table->text('key')->nullable();
                $table->text('secret')->nullable();
                $table->string('region')->nullable();
                $table->string('bucket')->nullable();
                $table->text('endpoint')->nullable();
                $table->text('root')->nullable();
                $table->boolean('use_path_style_endpoint')->default(false);
                $table->timestamps();
            });
        }

    }

    public function down(): void
    {
        Schema::dropIfExists('s3_sync_settings');
    }
};
