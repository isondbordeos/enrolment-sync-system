<?php

use App\Import\ImportBusyException;
use App\Import\ImportException;
use App\Import\ImportFileException;
use App\Import\ImportStateException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {})
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        $exceptions->render(fn (ImportFileException $e) => response()->json(['message' => $e->getMessage()], 422));
        $exceptions->render(fn (ImportStateException $e) => response()->json(['message' => $e->getMessage()], 409));
        $exceptions->render(fn (ImportBusyException $e) => response()->json(['message' => $e->getMessage()], 503, ['Retry-After' => '5']));
        $exceptions->render(fn (ImportException $e) => response()->json(['message' => $e->getMessage()], 409));

        $exceptions->dontReport([ImportException::class]);
    })->create();
