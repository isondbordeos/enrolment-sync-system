<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            ALTER TABLE imports
                ADD COLUMN preview_deletions JSONB NOT NULL DEFAULT '{"delete": 0, "kept": 0, "people": 0}',
                ADD COLUMN result_deletions JSONB
            SQL);

        DB::statement(<<<'SQL'
            CREATE TABLE import_deletions (
                import_id UUID NOT NULL REFERENCES imports (id) ON DELETE CASCADE,
                position INTEGER NOT NULL,
                email TEXT NOT NULL,
                first_name TEXT NOT NULL,
                last_name TEXT NOT NULL,
                course_code TEXT NOT NULL,
                role TEXT NOT NULL,
                status TEXT NOT NULL,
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
