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
    ->withMiddleware(function (Middleware $middleware): void {
        //
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // API requests always get JSON errors, never an HTML error page.
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // Expected import failures -> an HTTP status and the user-facing
        // message. Laravel tries these in order and uses the first whose
        // type matches, so the specific exceptions come before their parent,
        // ImportException.
        //   422 Unprocessable Content: the file itself can't be imported
        //   409 Conflict: the import isn't in a state that allows this
        //   503 Service Unavailable + Retry-After: busy, try again shortly
        $exceptions->render(fn (ImportFileException $e) => response()->json(['message' => $e->getMessage()], 422));
        $exceptions->render(fn (ImportStateException $e) => response()->json(['message' => $e->getMessage()], 409));
        $exceptions->render(fn (ImportBusyException $e) => response()->json(['message' => $e->getMessage()], 503, ['Retry-After' => '5']));
        $exceptions->render(fn (ImportException $e) => response()->json(['message' => $e->getMessage()], 409));

        // These are expected and already explained to the user, so they
        // don't need a stack trace in the error log.
        $exceptions->dontReport([ImportException::class]);
    })->create();
