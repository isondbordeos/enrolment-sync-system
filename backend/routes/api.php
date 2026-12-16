<?php

declare(strict_types=1);

use App\Http\Controllers\ImportController;
use Illuminate\Support\Facades\Route;

Route::get('/ping', fn () => ['message' => 'pong from Laravel']);

Route::controller(ImportController::class)->prefix('imports')->group(function (): void {
    Route::get('/', 'index');
    Route::post('/', 'store');
    Route::get('/{import}', 'show')->whereUuid('import');
    Route::get('/{import}/rows', 'rows')->whereUuid('import');
    Route::get('/{import}/deletions', 'deletions')->whereUuid('import');
    Route::post('/{import}/apply', 'apply')->whereUuid('import');
    Route::get('/{import}/rejects.csv', 'rejects')->whereUuid('import');
});
