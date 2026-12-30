<?php

declare(strict_types=1);

namespace H2bit\S3Sync\Database;

use Illuminate\Database\Eloquent\Model;

class S3SyncSetting extends Model
{
    protected $table = 's3_sync_settings';

    protected $guarded = ['id'];

    protected $casts = [
        'key' => 'encrypted',
        'secret' => 'encrypted',
        'use_path_style_endpoint' => 'boolean',
    ];
}
