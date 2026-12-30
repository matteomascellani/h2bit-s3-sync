<?php

declare(strict_types=1);

namespace H2bit\S3Sync\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;

class InstallCommand extends Command
{
    protected $signature = 's3-sync:install {--user= : Authenticated application user ID to authorize}';

    protected $description = 'Install S3 Sync tables and authorize an administrator for its settings page';

    public function handle(): int
    {
        $role = trim((string) config('s3-sync.authorization.role', ''));
        $migrationPath = realpath(__DIR__ . '/../../database/migrations');
        if (!$migrationPath) {
            throw new RuntimeException('S3 Sync migration directory was not found.');
        }

        Artisan::call('migrate', [
            '--path' => $migrationPath,
            '--realpath' => true,
            '--force' => true,
        ], $this->output);

        $userId = $this->option('user');
        if (!$userId && $role === '' && $this->input->isInteractive()) {
            $userId = $this->ask('User ID to authorize for S3 Sync settings');
        }

        if (!$userId && $role === '') {
            $this->error('Supply --user=<ID> to authorize an administrator. No user has been granted access.');
            return self::FAILURE;
        }

        if ($userId) {
            $model = config('auth.providers.users.model');
            if (!is_string($model) || !class_exists($model) || !method_exists($model, 'query')) {
                $this->error('The configured users provider does not expose an Eloquent model.');
                return self::FAILURE;
            }

            if (!$model::query()->whereKey($userId)->exists()) {
                $this->error('No application user was found with that ID.');
                return self::FAILURE;
            }
        }

        if (!Schema::hasTable('s3_sync_authorized_users')) {
            $this->error('The S3 Sync authorization table is missing; rerun the setup command.');
            return self::FAILURE;
        }

        if ($userId) {
            DB::table('s3_sync_authorized_users')->insertOrIgnore([
                'user_id' => (string) $userId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $path = '/' . trim((string) config('s3-sync.settings.path', 's3-sync/settings'), '/');
        $this->info('S3 Sync setup completed.');
        $this->line($role !== '' ? 'Authorized role: ' . Str::limit($role, 80) : 'Authorized user ID: ' . Str::limit((string) $userId, 80));
        $this->line('Settings page path: ' . $path);
        $this->comment('Settings require the configured role or an explicitly authorized user; credentials are encrypted at rest.');

        return self::SUCCESS;
    }
}
