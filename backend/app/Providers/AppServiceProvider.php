<?php

namespace App\Providers;

use App\Import\Importer;
use App\Import\Validation\LocalDateTimeParser;
use App\Import\Validation\Normaliser;
use App\Import\Validation\RowValidator;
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
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
