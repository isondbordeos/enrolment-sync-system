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
    /**
     * Register any application services.
     *
     * Laravel's "service container" builds objects for us: when a command or
     * controller asks for an Importer, the container calls the function
     * registered here. This is where configuration (config/import.php)
     * reaches the import classes, which themselves never read config. That
     * keeps them plain PHP and easy to test with any settings.
     */
    public function register(): void
    {
        // bind(): build a new instance each time one is asked for.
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

        // Signs and checks the MCP server's preview tokens with the app's secret key.
        $this->app->bind(PreviewTokens::class, static fn (): PreviewTokens => new PreviewTokens(
            (string) config('app.key'),
            (int) config('import.preview_token_ttl_minutes'),
        ));

        // The MCP server and its two tools. ApplyImportTool's constructor
        // only needs services, so the container builds it unaided.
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

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
