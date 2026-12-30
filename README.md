# H2bit S3 Sync

A Laravel package for keeping a local Laravel filesystem as the serving source while synchronizing media to an external S3-compatible recovery bucket. Laravel Storage writes can be mirrored automatically through an opt-in tracked disk; the package also provides analysis, explicit upload, and restore tools.

The package is designed for Laravel applications with or without Filament. Its settings page and access control do not require host-app routes, models, or migrations. If Filament is installed, the package automatically adds a native S3 Sync page to configured Filament panels; otherwise it serves the framework-native Blade settings page.

## Requirements

- PHP 8.2 or newer
- Laravel 10, 11, or 12

## 1. Install in a Laravel application

After the package is published to a Composer repository, install it and the Flysystem S3 adapter required for bucket operations:

```sh
composer require h2bit/s3-sync
composer require league/flysystem-aws-s3-v3
```

Configure the administrator role before running package setup:

```dotenv
S3_SYNC_ROLE=Root
```

Use the role name expected by the application's user model. If the application does not have a role system, leave this variable unset and authorize a specific user with `php artisan s3-sync:install --user=<USER_ID>`.

Then run:

```sh
php artisan s3-sync:install
```

The command runs this package's migrations. For production deploys, run Laravel's normal `php artisan migrate --force` and then `php artisan s3-sync:install`. Setup can be rerun safely. Laravel package discovery registers the provider automatically. The default settings page is `/s3-sync/settings`; configure `S3_SYNC_SETTINGS_PATH` to change it. Access requires authentication and the configured role or explicit user allowlist.

### Install from a local checkout (development only)

In the Laravel host application's `composer.json`, add a local path repository. Adjust the relative path so it points to this package directory:

```json
{
  "repositories": [
    {
      "type": "path",
      "url": "../h2bit-s3-sync",
      "options": { "symlink": true }
    }
  ],
  "require": {
    "h2bit/s3-sync": "*@dev"
  }
}
```

Then run `composer update h2bit/s3-sync` from the host application. Composer's path repository symlinks this working package during development. For a permanent install, publish the package to a Composer repository and use a tagged version.

Laravel discovers the service provider automatically. To publish the package configuration, run:

```sh
php artisan vendor:publish --tag=s3-sync-config
```

## 2. Configure the bucket and local source

Open the protected settings page and set the local source disk plus the S3-compatible provider, region, bucket, endpoint, credentials, and optional destination prefix. The source remains on the local filesystem; the bucket is the synchronized backup.

Credentials are encrypted in the package database. Keep `APP_KEY` stable and backed up; never commit credentials or `APP_KEY`.

After saving complete destination settings, the **Manage sync** tab provides SHA-256-based analysis, explicit uploads, and restore controls. The web inventory is shown without pagination and is capped at `S3_SYNC_MAX_LISTED_FILES` files (default 100) to keep page requests bounded; individual web actions are limited by `S3_SYNC_MAX_FILES_PER_RUN` (default 25). The bulk “sync all unsynced” operation scans the entire local disk in a background job and reports progress; it is not restricted to the displayed inventory cap.

## 3. Enable automatic mirroring through Laravel Storage

The package registers the `s3-sync-local` driver and automatically wraps the selected Laravel disk in place. By default it wraps `public` under the same name, so existing calls to `Storage::disk('public')` continue to work. The settings page offers a dropdown of configured local disks; saving a choice makes the package wrap that disk on the following request. The wrapped disk must use Laravel's `local` driver. For example, an application with a local disk named `media-public` can select that disk in the settings page. Only calls using the selected disk name are intercepted; calls to another disk are unaffected.

Defaults (no additional Laravel disk definition is needed):

```dotenv
S3_SYNC_LOCAL_DISK=public
S3_SYNC_SOURCE_DISK=public
```

No media writer change is needed when it already uses the selected disk name (default: `Storage::disk('public')`). Laravel reads, URLs, and serving continue to resolve from the original local root. Direct PHP filesystem calls that bypass Laravel Storage cannot be intercepted.

Laravel `put`, `write`, `writeStream`, uploaded-file writes, `copy`, and `move` calls on the tracked disk queue an upload/update job after the local operation succeeds. `delete` and `deleteDirectory` calls queue removal of corresponding bucket objects. Use tracked-disk deletion only in flows where the deletion is intentional and authorized.

Run a Laravel queue worker for background processing and retries. With the `sync` queue connection, jobs run inline. A bucket outage does not roll back a successful local write. Monitor failed jobs and use analysis plus explicit upload to reconcile them. Direct PHP filesystem calls, shell commands, and operations through the original untracked local disk bypass interception; use inventory/analysis to identify such files and explicitly upload them.

## 4. Initial upload and routine use

After enabling the wrapper, upload files that existed beforehand:

```sh
php artisan s3-sync:analyze --all
php artisan s3-sync:upload --all
```

The `--all` upload asks for confirmation and copies every file found on the configured source disk. A differing bucket object is replaced only by an explicit upload.

CLI operations (run from the host application):

```sh
php artisan s3-sync:analyze --all
php artisan s3-sync:upload --all
php artisan s3-sync:upload path/to/file.jpg
php artisan s3-sync:restore path/to/file.jpg
php artisan s3-sync:restore path/to/file.jpg --overwrite
```

`restore` preserves an existing local file by default; `restore --all` restores bucket-only files from the bounded inventory and skips differing local files. `--overwrite` explicitly allows replacing a differing local file. Successful uploads/restores update the package's last-common-SHA-256 manifest.

## 5. Restore and deletion rules

If a file disappears locally unexpectedly, the bucket copy remains. Find the `remote_only` entry in **Manage sync** and restore it, or run `php artisan s3-sync:restore path/to/file.jpg`. The restored file is written to local storage and continues to be served locally.

An inventory difference never deletes anything from the bucket. Only an explicit delete through the tracked disk propagates deletion. If an authorized deletion currently uses another disk or direct filesystem calls, change that specific code path to delete through the tracked disk or call `SyncManager::deleteRemoteAfterAuthorizedLocalDelete()` after the authorized local delete succeeds. Never invoke remote deletion from a generic cleanup or reconciliation task.

## 6. Optional configuration and UI

Publish configuration with `php artisan vendor:publish --tag=s3-sync-config`. Relevant environment options include `S3_SYNC_SETTINGS_PATH`, `S3_SYNC_ROLE`, `S3_SYNC_LOCAL_DISK` (existing local disk to wrap, default `public`), `S3_SYNC_SOURCE_DISK` (same-name tracked disk, default `public`), `S3_SYNC_MAX_LISTED_FILES`, and `S3_SYNC_MAX_FILES_PER_RUN`.

Filament is optional and is never installed by this package. If `filament/filament` is present, the package registers its native settings page on configured panels. Set `S3_SYNC_FILAMENT_ENABLED=false` to disable it or `S3_SYNC_FILAMENT_NAVIGATION_GROUP` to change its navigation group. Without Filament, the package uses its Blade settings page.

## Safe local inventory

Run `php artisan s3-sync:inventory --limit=100` to list paths and sizes from the configured local source disk. This is a read-only local inventory; it does not copy or delete files.

## Development and testing

Install dependencies with Composer, then run `composer test`. Orchestra Testbench is used to test package integration without requiring a full Laravel application.

## Notes

Install `league/flysystem-aws-s3-v3` in the host application to enable destination transfers. Transfer failures are reported per run without printing credentials; source objects remain untouched.
