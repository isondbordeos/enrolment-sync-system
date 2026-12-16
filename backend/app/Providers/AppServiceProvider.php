<?php

namespace App\Providers;

use App\Import\Importer;
use App\Import\ImportService;
use App\Import\PreviewTokens;
use App\Import\Validation\LocalDateTimeParser;
use App\Import\Validation\Normaliser;
use App\Import\Validation\RowValidator;
use App\Mcp\McpServer;
use App\Mcp\Tools\ApplyImportTool;
use App\Mcp\Tools\PreviewImportTool;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Connection;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(RowValidator::class, static fn (Application $app): RowValidator => new RowValidator(
            new Normaliser,
            new LocalDateTimeParser((string) config('import.timezone')),
        ));

        $this->app->bind(Importer::class, static fn (Application $app): Importer => new Importer(
            $app->make(Connection::class),
            $app->make(RowValidator::class),
            (string) config('import.timezone'),
            (int) config('import.lock_wait_seconds'),
        ));

        $this->app->bind(PreviewTokens::class, static fn (): PreviewTokens => new PreviewTokens(
            (string) config('app.key'),
            (int) config('import.preview_token_ttl_minutes'),
        ));

        $this->app->bind(PreviewImportTool::class, static fn (Application $app): PreviewImportTool => new PreviewImportTool(
            $app->make(ImportService::class),
            $app->make(PreviewTokens::class),
            (int) config('import.preview_token_ttl_minutes'),
            config('import.frontend_url') ?: null,
        ));
        $this->app->bind(McpServer::class, static fn (Application $app): McpServer => new McpServer([
            $app->make(PreviewImportTool::class),
            $app->make(ApplyImportTool::class),
        ]));
    }

    public function boot(): void {}
}
