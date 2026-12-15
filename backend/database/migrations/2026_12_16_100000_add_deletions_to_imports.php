<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Imports can now delete stored enrolments that the file no longer
 * contains. The web UI must show those before Apply, and what happened
 * after, so they're saved alongside the import's rows.
 *
 *   imports.preview_deletions / result_deletions
 *       Totals: {"delete": 3, "kept": 1, "people": 1}
 *   import_deletions
 *       One row per stored enrolment left out of the file: the preview's
 *       list, replaced by what actually happened once applied.
 */
return new class extends Migration
{
    public function up(): void
    {
        // DEFAULT fills in existing imports (from before deletions existed),
        // which deleted nothing.
        DB::statement(<<<'SQL'
            ALTER TABLE imports
                ADD COLUMN preview_deletions JSONB NOT NULL DEFAULT '{"delete": 0, "kept": 0, "people": 0}',
                ADD COLUMN result_deletions JSONB
            SQL);

        DB::statement(<<<'SQL'
            CREATE TABLE import_deletions (
                import_id UUID NOT NULL REFERENCES imports (id) ON DELETE CASCADE,
                -- Deletions have no line in the file, so they're numbered in
                -- the order reported (by email, then course) for paging.
                position INTEGER NOT NULL,
                email TEXT NOT NULL,
                first_name TEXT NOT NULL,
                last_name TEXT NOT NULL,
                course_code TEXT NOT NULL,
                role TEXT NOT NULL,
                status TEXT NOT NULL,
                -- true: deleted (in a preview: will be). false: kept, see message.
                deleted BOOLEAN NOT NULL,
                removes_person BOOLEAN NOT NULL,
                message TEXT NOT NULL,
                PRIMARY KEY (import_id, position)
            )
            SQL);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE IF EXISTS import_deletions');
        DB::statement('ALTER TABLE imports DROP COLUMN IF EXISTS preview_deletions, DROP COLUMN IF EXISTS result_deletions');
    }
};
