<?php

declare(strict_types=1);

/*
 * Report how much memory a PHP process used at its busiest moment.
 *
 * Not part of the application: it's loaded into another PHP command with
 * PHP's auto_prepend_file setting, which runs a file before the script:
 *
 *   php -d auto_prepend_file=scripts/report-peak-memory.php bin/sync import ...
 *
 * When the process ends, the shutdown function below writes one line to
 * standard error, so it doesn't mix with the command's real output:
 *
 *   peak_memory_mb=36.0
 *
 * memory_get_peak_usage(true) is the memory PHP actually reserved from the
 * operating system: the figure that memory_limit is checked against.
 */
register_shutdown_function(static function (): void {
    // php://stderr rather than the STDERR constant: STDERR exists only on the
    // command line, while this also works in PHP's built-in web server
    // (where the line lands in the server's log).
    file_put_contents('php://stderr', sprintf("peak_memory_mb=%.1f\n", memory_get_peak_usage(true) / 1024 / 1024));
});
