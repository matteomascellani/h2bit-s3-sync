# H2bit S3 Sync

A Laravel package foundation for syncing media from a Laravel filesystem disk to an external S3-compatible object store (AWS S3, Hetzner Object Storage, and compatible providers).

The package is designed for Laravel applications with or without Filament. Filament will remain an optional integration; a framework-native configuration page is planned so Filament is not required. This initial scaffold does not yet test connections, expose a UI, enumerate media, or transfer files.

## Requirements

- PHP 8.2 or newer
- Laravel 10, 11, or 12

## Temporary local development installation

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

## Initial configuration

The package configuration is `config/s3-sync.php`. It supports selecting a source filesystem disk and recording standard S3-compatible connection fields (credentials, region, bucket, endpoint, path-style mode, and destination prefix). Keep credentials in the host application's environment or secret manager; do not commit them.

The dashboard is disabled by default. Before enabling any settings UI, authentication, authorization, CSRF protection, and secret handling will be implemented and verified.

## Development

Install dependencies with Composer, then run `composer test`. Orchestra Testbench is used to test package integration without requiring a full Laravel application.

## Planned next steps

1. Add validation and a safe connection-test operation for AWS and S3-compatible endpoints.
2. Add an authenticated Laravel-native configuration page, with optional Filament UI integration.
3. Define media selection/preview and sync behavior, including retries, logging, and conflict handling.
4. Add integration tests using a local S3-compatible test service.
