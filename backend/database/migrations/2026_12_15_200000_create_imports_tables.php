<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Tables that remember web-UI imports between HTTP requests.
 *
 * The CLI does an import in one go. In the browser it takes several requests:
 * upload (and preview) -> look through the preview -> apply -> download
 * rejects.csv. Each request is a fresh PHP process, so the uploaded file
 * and its classified rows have to be stored somewhere in between.
 *
 *   imports      one row per uploaded file: where it's stored, its status,
 *                and the totals of the preview and of the applied result
 *   import_rows  one row per CSV data row: action, reason, message and the
 *                original values. Holds the preview, replaced by the actual
 *                results once the import is applied.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE imports (
                -- A UUID rather than 1, 2, 3...: it can't be guessed, so one
                -- user can't page through other uploads by changing a number
                -- in the URL.
                id UUID PRIMARY KEY,

                -- The name the file had on the user's computer, for display only.
                original_filename TEXT NOT NULL,
                -- Where the upload is kept, relative to storage/app/private.
                stored_path TEXT NOT NULL,
                -- SHA-256 fingerprint of the file, checked again before applying,
                -- so we never apply something other than what was previewed.
                file_sha256 TEXT NOT NULL,
                file_size BIGINT NOT NULL,
                -- The file's header columns, in file order. JSONB doesn't keep
                -- object key order, but it does keep array order, and
                -- rejects.csv needs the original order.
                columns JSONB NOT NULL,

                -- previewed -> applying -> applied. "applying" is claimed
                -- atomically, so double-clicking Apply can't run it twice.
                status TEXT NOT NULL,
                -- {"create": 32, "update": 0, ...}
                preview_counts JSONB NOT NULL,
                result_counts JSONB,
                -- Why the last apply attempt failed, if it did.
                error TEXT,

                created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
                updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
                applied_at TIMESTAMPTZ,

                CONSTRAINT imports_status_valid CHECK (status IN ('previewed', 'applying', 'applied'))
            )
            SQL);

        DB::statement(<<<'SQL'
            CREATE TABLE import_rows (
                -- ON DELETE CASCADE: deleting an import deletes its rows too.
                import_id UUID NOT NULL REFERENCES imports (id) ON DELETE CASCADE,
                line INTEGER NOT NULL,
                action TEXT NOT NULL,
                reason TEXT NOT NULL,
                message TEXT NOT NULL,
                -- The row's original values (column => value) for display
                -- and for rejects.csv.
                raw JSONB NOT NULL,
                PRIMARY KEY (import_id, line)
            )
            SQL);

        // The preview's filters ask for "rows of this import with this action
        // (and reason), in line order", so the index has those columns in
        // that order. A query can then jump straight to the matching rows,
        // even in a 200,000-row import.
        DB::statement('CREATE INDEX import_rows_filter_index ON import_rows (import_id, action, reason, line)');
    }

    public function down(): void
    {
        DB::statement('DROP TABLE IF EXISTS import_rows');
        DB::statement('DROP TABLE IF EXISTS imports');
    }
};
