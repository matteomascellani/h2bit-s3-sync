<?php

declare(strict_types=1);

use H2bit\S3Sync\Http\Controllers\SettingsController;
use Illuminate\Support\Facades\Route;

Route::get('/', [SettingsController::class, 'index'])->name('index');
Route::put('/', [SettingsController::class, 'update'])->name('update');
Route::post('/sync', [SettingsController::class, 'sync'])->name('sync');
Route::post('/sync-unsynced', [SettingsController::class, 'syncUnsynced'])->name('sync-unsynced');
Route::get('/sync-progress/{operation}', [SettingsController::class, 'syncProgress'])->name('sync-progress');
Route::post('/restore', [SettingsController::class, 'restore'])->name('restore');
