<?php

declare(strict_types=1);

namespace App\Console\Commands;

// The namespace above matches the folder (app/ -> App\), which is how
// Composer's PSR-4 autoloader finds this file from the class name.

/**
 * Process exit codes shared by the sync commands.
 *
 * When a program ends it returns a number to whatever started it. 0 means
 * success and anything else means failure. Scripts and CI read it with
 * `$?`, for example:  php bin/sync import ... || echo "import failed"
 *
 * Giving the numbers names avoids "magic numbers" scattered through the code.
 *
 * "final" means no other class may extend this one. It's only a holder for
 * constants.
 */
final class ExitCode
{
    // "public const int" is a typed class constant (PHP 8.3+), used as
    // ExitCode::OK.

    /** Everything worked. */
    public const int OK = 0;

    /** The command ran but could not finish (bad file, database error, ...). */
    public const int FAILURE = 1;

    /**
     * The command line itself was wrong (missing or invalid option).
     * 2 is the usual Unix convention for usage errors.
     */
    public const int USAGE = 2;
}
