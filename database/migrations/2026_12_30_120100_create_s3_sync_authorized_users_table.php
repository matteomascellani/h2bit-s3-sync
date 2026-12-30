<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('s3_sync_authorized_users')) {
            return;
        }

        Schema::create('s3_sync_authorized_users', function (Blueprint $table): void {
            $table->id();
            $table->string('user_id')->unique();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('s3_sync_authorized_users');
    }
};
