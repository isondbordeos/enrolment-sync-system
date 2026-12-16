<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE imports (
                id UUID PRIMARY KEY,

                original_filename TEXT NOT NULL,
                stored_path TEXT NOT NULL,
                file_sha256 TEXT NOT NULL,
                file_size BIGINT NOT NULL,
                columns JSONB NOT NULL,

                status TEXT NOT NULL,
                preview_counts JSONB NOT NULL,
                result_counts JSONB,
                error TEXT,

                created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
                updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
                applied_at TIMESTAMPTZ,

                CONSTRAINT imports_status_valid CHECK (status IN ('previewed', 'applying', 'applied'))
            )
            SQL);

        DB::statement(<<<'SQL'
            CREATE TABLE import_rows (
                import_id UUID NOT NULL REFERENCES imports (id) ON DELETE CASCADE,
                line INTEGER NOT NULL,
                action TEXT NOT NULL,
                reason TEXT NOT NULL,
                message TEXT NOT NULL,
                raw JSONB NOT NULL,
                PRIMARY KEY (import_id, line)
            )
            SQL);

        DB::statement('CREATE INDEX import_rows_filter_index ON import_rows (import_id, action, reason, line)');
    }

    public function down(): void
    {
        DB::statement('DROP TABLE IF EXISTS import_rows');
        DB::statement('DROP TABLE IF EXISTS imports');
    }
};
