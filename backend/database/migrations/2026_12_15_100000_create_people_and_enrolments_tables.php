<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * A migration is a versioned change to the database schema. Laravel records
 * each migration it has run in the "migrations" table, so running them again
 * only applies the new ones. That's what makes `create-schema` safe to repeat.
 *
 * The tables are written in plain PostgreSQL rather than Laravel's schema
 * builder because:
 *   - CHECK constraints (allowed roles, lowercase emails, end after start)
 *     have no schema-builder equivalent;
 *   - reviewers can read the exact DDL that runs.
 *
 * The constraints are a second line of defence. The importer validates every
 * row before writing, but if a bug ever let bad data through, the database
 * refuses it instead of storing it quietly.
 *
 * "return new class extends Migration" defines and returns an anonymous
 * class, so migration class names can never clash.
 */
return new class extends Migration
{
    /** Create the tables. Laravel calls this on `migrate` / `create-schema`. */
    public function up(): void
    {
        // --- people --------------------------------------------------------
        // One row per person. The brief says "email addresses identify
        // people", so email is the natural key and must be unique.
        DB::statement(<<<'SQL'
            CREATE TABLE people (
                -- Surrogate key: a number that never changes, used by foreign
                -- keys. GENERATED ALWAYS AS IDENTITY is the standard-SQL form
                -- of an auto-increment column.
                id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,

                -- Stored normalised (see the CHECK below), so the UNIQUE
                -- constraint treats User@Example.com and user@example.com as
                -- the same person.
                email TEXT NOT NULL,

                -- Display names, normalised by the importer before saving
                -- (whitespace collapsed, consistent capitalisation).
                first_name TEXT NOT NULL,
                last_name TEXT NOT NULL,

                -- source_updated_at of the file row that last set this
                -- person's names. A row older than this never overwrites them.
                source_updated_at TIMESTAMPTZ NOT NULL,

                -- When this database row was created and last changed. These
                -- are our own bookkeeping, not data from the SIS.
                created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
                updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),

                CONSTRAINT people_email_unique UNIQUE (email),
                -- Safety net: an email that isn't lowercase and trimmed would
                -- create a duplicate person, so the database rejects it.
                CONSTRAINT people_email_normalised CHECK (email = lower(btrim(email)) AND email <> ''),
                CONSTRAINT people_names_not_blank CHECK (btrim(first_name) <> '' AND btrim(last_name) <> '')
            )
            SQL);

        // --- enrolments ----------------------------------------------------
        // One row per (person, course). The person's role in the course is
        // an attribute, not part of the key: the brief treats two different
        // roles for the same person and course as a conflict
        // (role_conflict_in_file), so a person has exactly one role per course.
        DB::statement(<<<'SQL'
            CREATE TABLE enrolments (
                id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,

                -- Which person. ON DELETE RESTRICT: a person who still has
                -- enrolments can't be deleted by accident.
                person_id BIGINT NOT NULL REFERENCES people (id) ON DELETE RESTRICT,

                -- Course codes come from the SIS as-is (e.g. CS101). There is
                -- no courses table because the file carries no other course data.
                course_code TEXT NOT NULL,

                -- TEXT + CHECK instead of a Postgres ENUM type: just as safe,
                -- and easier to change later (adding an ENUM value can't be
                -- done inside every kind of transaction).
                role TEXT NOT NULL,
                status TEXT NOT NULL,

                -- TIMESTAMPTZ stores an absolute moment, kept internally in
                -- UTC. The file's local Pacific/Auckland times are converted
                -- before they get here, and the connection's time zone is UTC
                -- (config/database.php), so they're also read back as UTC.
                starts_at TIMESTAMPTZ NOT NULL,
                ends_at TIMESTAMPTZ NOT NULL,

                -- Version of this enrolment in the SIS. An import only
                -- updates the row when the file's value is newer (the brief's
                -- "never overwrite stored data with older data").
                source_updated_at TIMESTAMPTZ NOT NULL,

                created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
                updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),

                -- The natural key. This also creates an index, which the
                -- import uses to find existing enrolments quickly.
                CONSTRAINT enrolments_person_course_unique UNIQUE (person_id, course_code),
                CONSTRAINT enrolments_course_code_not_blank CHECK (btrim(course_code) <> ''),
                CONSTRAINT enrolments_role_valid CHECK (role IN ('student', 'teacher', 'assistant')),
                CONSTRAINT enrolments_status_valid CHECK (status IN ('active', 'suspended')),
                -- Mirrors the importer's ends_before_start check. An
                -- enrolment may start and end at the same moment.
                CONSTRAINT enrolments_ends_after_start CHECK (ends_at >= starts_at)
            )
            SQL);

        // Listing a course's enrolments is a likely query (UI, reports). The
        // UNIQUE index above starts with person_id, so it can't serve that.
        DB::statement('CREATE INDEX enrolments_course_code_index ON enrolments (course_code)');
    }

    /**
     * Undo up(). Used by `php artisan migrate:rollback` during development.
     * Enrolments go first, because they reference people.
     */
    public function down(): void
    {
        DB::statement('DROP TABLE IF EXISTS enrolments');
        DB::statement('DROP TABLE IF EXISTS people');
    }
};
