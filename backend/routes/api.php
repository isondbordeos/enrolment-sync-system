<?php

declare(strict_types=1);

use App\Http\Controllers\ImportController;
use Illuminate\Support\Facades\Route;

/*
 * API routes. Laravel prefixes everything in this file with /api, so
 * Route::get('/ping') answers at /api/ping.
 */

// Health check used by the web UI to show whether the backend is reachable.
Route::get('/ping', fn () => ['message' => 'pong from Laravel']);

// The import workflow: upload -> preview rows -> apply -> rejects.csv.
// whereUuid('import') rejects ids that aren't UUIDs with a 404, before they
// reach the database (where an invalid UUID would cause an SQL error).
Route::controller(ImportController::class)->prefix('imports')->group(function (): void {
    Route::get('/', 'index');
    Route::post('/', 'store');
    Route::get('/{import}', 'show')->whereUuid('import');
    Route::get('/{import}/rows', 'rows')->whereUuid('import');
    Route::get('/{import}/deletions', 'deletions')->whereUuid('import');
    Route::post('/{import}/apply', 'apply')->whereUuid('import');
    Route::get('/{import}/rejects.csv', 'rejects')->whereUuid('import');
});
