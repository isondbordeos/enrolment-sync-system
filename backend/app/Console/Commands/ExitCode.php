<?php

declare(strict_types=1);

namespace App\Console\Commands;

/**
 * Process exit codes shared by the sync commands.
 */
final class ExitCode
{
    public const int OK = 0;

    /** The command ran but could not finish (bad file, database error, ...). */
    public const int FAILURE = 1;

    /** The command line itself was wrong (missing or invalid option). */
    public const int USAGE = 2;
}
