<?php

use Illuminate\Support\Facades\Route;
use Modules\Apps\Http\Controllers\ReleaseController;

Route::get('apps/releases/{release}/download', [ReleaseController::class, 'download'])
    ->middleware('signed')
    ->name('apps.download');

Route::middleware('auth:sanctum')->group(function () {
    Route::get('apps/{platform}/latest', [ReleaseController::class, 'latest']);
    Route::post('apps/{platform}/releases', [ReleaseController::class, 'store']);
});
