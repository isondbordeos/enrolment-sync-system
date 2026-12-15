<?php

declare(strict_types=1);

namespace App\Import;

/**
 * What an import does (or would do) with one CSV row. The values are the
 * exact action names the brief requires in `--format=json` output.
 */
enum Action: string
{
    /** A new enrolment will be written. */
    case Create = 'create';

    /** An existing enrolment (or its person's name) will be changed. */
    case Update = 'update';

    /** The database already matches this row: nothing to write. */
    case Unchanged = 'unchanged';

    /** The row is not used: it's invalid, a duplicate, or older than what we have. */
    case Skip = 'skip';

    /** The row contradicts another row in the same file, so neither is trusted. */
    case Conflict = 'conflict';

    /** Does applying the import write something for this row? */
    public function writes(): bool
    {
        return $this === self::Create || $this === self::Update;
    }
}
