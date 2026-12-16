<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE people (
                id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,

                email TEXT NOT NULL,

                first_name TEXT NOT NULL,
                last_name TEXT NOT NULL,

                source_updated_at TIMESTAMPTZ NOT NULL,

                created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
                updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),

                CONSTRAINT people_email_unique UNIQUE (email),
                CONSTRAINT people_email_normalised CHECK (email = lower(btrim(email)) AND email <> ''),
                CONSTRAINT people_names_not_blank CHECK (btrim(first_name) <> '' AND btrim(last_name) <> '')
            )
            SQL);

        DB::statement(<<<'SQL'
            CREATE TABLE enrolments (
                id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,

                person_id BIGINT NOT NULL REFERENCES people (id) ON DELETE RESTRICT,

                course_code TEXT NOT NULL,

                role TEXT NOT NULL,
                status TEXT NOT NULL,

                starts_at TIMESTAMPTZ NOT NULL,
                ends_at TIMESTAMPTZ NOT NULL,

                source_updated_at TIMESTAMPTZ NOT NULL,

                created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
                updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),

                CONSTRAINT enrolments_person_course_unique UNIQUE (person_id, course_code),
                CONSTRAINT enrolments_course_code_not_blank CHECK (btrim(course_code) <> ''),
                CONSTRAINT enrolments_role_valid CHECK (role IN ('student', 'teacher', 'assistant')),
                CONSTRAINT enrolments_status_valid CHECK (status IN ('active', 'suspended')),
                CONSTRAINT enrolments_ends_after_start CHECK (ends_at >= starts_at)
            )
            SQL);

        DB::statement('CREATE INDEX enrolments_course_code_index ON enrolments (course_code)');
    }

    public function down(): void
    {
        DB::statement('DROP TABLE IF EXISTS enrolments');
        DB::statement('DROP TABLE IF EXISTS people');
    }
};
