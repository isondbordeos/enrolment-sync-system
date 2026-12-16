<?php

declare(strict_types=1);

namespace App\Console\Commands;

final class ExitCode
{
    public const int OK = 0;

    public const int FAILURE = 1;

    public const int USAGE = 2;
}
