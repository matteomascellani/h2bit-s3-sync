<?php

declare(strict_types=1);

namespace H2bit\S3Sync\Database;

use Illuminate\Database\Eloquent\Model;

class S3SyncFile extends Model
{
    protected $table = 's3_sync_files';

    protected $guarded = ['id'];

    protected $casts = ['last_synced_at' => 'datetime'];
}
