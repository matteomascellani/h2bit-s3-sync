# Project instructions

- This repository is a Composer library package for Laravel, not a standalone Laravel app.
- Keep Filament optional. Core configuration and sync functionality must work without Filament.
- Never expose S3 credentials in rendered output, logs, or exception messages.
- Do not enable a dashboard route without authentication and authorization middleware.
- Keep provider-specific S3 behavior behind Laravel's filesystem abstraction where possible.
- Run the package test suite after changes when dependencies are available.
- Never create or push a release tag, or publish a new Packagist version, until the changes have been tested locally, the full available test suite passes, and relevant static/syntax checks show no errors. If tests cannot run or any relevant error remains, stop before release and report the blocker.
