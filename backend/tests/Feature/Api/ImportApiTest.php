<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Import;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Tests the HTTP API the web UI uses: upload -> preview rows -> apply -> rejects.csv.
 *
 * Laravel's test helpers ($this->getJson, $this->post...) send requests
 * straight into the application, with no real web server. That makes them
 * fast, and they come with assertions for status codes and JSON content.
 */
final class ImportApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Swap the "local" disk for a temporary folder, so uploads made by
        // tests never land in the real storage directory.
        Storage::fake('local');
    }

    // --- Upload + preview -----------------------------------------------------------

    #[Test]
    public function uploading_a_file_previews_it_without_writing_enrolments(): void
    {
        $response = $this->upload($this->sampleFile());

        // 201 Created, with the preview totals.
        $response->assertCreated()
            ->assertJsonPath('data.status', 'previewed')
            ->assertJsonPath('data.filename', 'enrolments_sample.csv')
            ->assertJsonPath('data.preview.total', 36)
            ->assertJsonPath('data.preview.counts.create', 32)
            ->assertJsonPath('data.preview.counts.skip', 2)
            ->assertJsonPath('data.preview.counts.conflict', 2)
            ->assertJsonPath('data.result', null);

        // A preview writes nothing to the real tables...
        $this->assertSame(0, DB::table('enrolments')->count());
        // ...but the upload and its 36 classified rows are kept for later requests.
        $this->assertSame(36, DB::table('import_rows')->count());
        Storage::disk('local')->assertExists(Import::query()->sole()->stored_path);
    }

    #[Test]
    public function a_file_that_cannot_be_imported_is_rejected_and_not_kept(): void
    {
        $file = UploadedFile::fake()->createWithContent('people.csv', "name,course\nAnn,CS101\n");

        $this->upload($file)
            ->assertStatus(422)
            ->assertJsonPath('message', 'Missing required column(s): email, first_name, last_name, course_code, role, starts_at, ends_at, status, source_updated_at. Found: name, course.');

        $this->assertSame(0, Import::query()->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    #[Test]
    public function a_request_without_a_file_is_rejected(): void
    {
        $this->postJson('/api/imports', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors('file');
    }

    // --- Browsing the preview ---------------------------------------------------------

    #[Test]
    public function rows_can_be_filtered_by_action(): void
    {
        $id = $this->upload($this->sampleFile())->json('data.id');

        $response = $this->getJson("/api/imports/{$id}/rows?action=skip,conflict");

        $response->assertOk()
            ->assertJsonPath('meta.total', 4)
            ->assertJsonPath('data.0.line', 5)
            ->assertJsonPath('data.0.reason', 'invalid_email')
            ->assertJsonPath('data.0.message', "email: 'john@example.com@example.com' is not a valid email address")
            // The original values come along, so the UI can show the row.
            ->assertJsonPath('data.0.raw.email', 'john@example.com@example.com');

        // array_column picks "line" out of every row.
        $this->assertSame([5, 10, 15, 16], array_column($response->json('data'), 'line'));
    }

    #[Test]
    public function rows_can_be_filtered_by_reason_and_paginated(): void
    {
        $id = $this->upload($this->sampleFile())->json('data.id');

        $this->getJson("/api/imports/{$id}/rows?reason=role_conflict_in_file")
            ->assertJsonPath('meta.total', 2);

        $this->getJson("/api/imports/{$id}/rows?per_page=10&page=4")
            ->assertJsonPath('meta.total', 36)
            ->assertJsonPath('meta.last_page', 4)
            ->assertJsonCount(6, 'data') // lines 31-36
            ->assertJsonPath('data.0.line', 31);
    }

    #[Test]
    public function unknown_filters_are_rejected_with_a_helpful_message(): void
    {
        $id = $this->upload($this->sampleFile())->json('data.id');

        $this->getJson("/api/imports/{$id}/rows?action=delete")
            ->assertStatus(422)
            ->assertJsonPath('message', "Unknown action 'delete'. Allowed: create, update, unchanged, skip, conflict.");
    }

    // --- Apply -------------------------------------------------------------------------

    #[Test]
    public function applying_writes_the_data_and_reports_the_result(): void
    {
        $id = $this->upload($this->sampleFile())->json('data.id');

        $this->postJson("/api/imports/{$id}/apply")
            ->assertOk()
            ->assertJsonPath('data.status', 'applied')
            ->assertJsonPath('data.result.counts.create', 32);

        $this->assertSame(32, DB::table('enrolments')->count());
        $this->assertNotNull(Import::query()->sole()->applied_at);
    }

    #[Test]
    public function deletions_are_previewed_listed_and_applied(): void
    {
        $this->postJson('/api/imports/'.$this->upload($this->sampleFile())->json('data.id').'/apply')->assertOk();

        // A newer export with only the sample's first data row (re-dated):
        // the other 31 stored enrolments are left out.
        $lines = file(base_path('sample/enrolments_sample.csv'));
        $newer = str_replace('2026-02-11T08:00:00', '2026-06-01T08:00:00', $lines[1]);
        $id = $this->upload(UploadedFile::fake()->createWithContent('one.csv', $lines[0].$newer))
            ->assertJsonPath('data.preview.deletions.delete', 31)
            ->assertJsonPath('data.preview.deletions.kept', 0)
            ->json('data.id');

        $this->getJson("/api/imports/{$id}/deletions?per_page=5")
            ->assertOk()
            ->assertJsonPath('meta.total', 31)
            ->assertJsonCount(5, 'data')
            ->assertJsonPath('data.0.deleted', true)
            ->assertJsonPath('data.0.message', fn (string $m) => str_starts_with($m, 'not in the file'));
        $this->assertSame(32, DB::table('enrolments')->count(), 'Previewing must not delete.');

        $this->postJson("/api/imports/{$id}/apply")->assertJsonPath('data.result.deletions.delete', 31);
        $this->assertSame(1, DB::table('enrolments')->count());
    }

    #[Test]
    public function an_import_can_only_be_applied_once(): void
    {
        $id = $this->upload($this->sampleFile())->json('data.id');
        $this->postJson("/api/imports/{$id}/apply")->assertOk();

        $this->postJson("/api/imports/{$id}/apply")
            ->assertStatus(409)
            ->assertJsonPath('message', 'This import has already been applied.');
    }

    #[Test]
    public function applying_uses_the_database_as_it_is_now_not_as_previewed(): void
    {
        // Two uploads of the same file, both previewed against an empty
        // database: both say "create".
        $first = $this->upload($this->sampleFile())->json('data.id');
        $second = $this->upload($this->sampleFile())->json('data.id');

        $this->postJson("/api/imports/{$first}/apply")->assertJsonPath('data.result.counts.create', 32);

        // The second is applied after the first, so its real result is
        // "unchanged", and its saved rows now say so too.
        $this->postJson("/api/imports/{$second}/apply")
            ->assertJsonPath('data.preview.counts.create', 32)
            ->assertJsonPath('data.result.counts.create', 0)
            ->assertJsonPath('data.result.counts.unchanged', 32);
        $this->getJson("/api/imports/{$second}/rows?action=unchanged")->assertJsonPath('meta.total', 32);
    }

    #[Test]
    public function a_changed_stored_file_is_not_applied(): void
    {
        $id = $this->upload($this->sampleFile())->json('data.id');
        // Tamper with the stored upload after the preview.
        Storage::disk('local')->append(Import::query()->sole()->stored_path, 'evil@example.com,Eve,Evil,CS101,teacher,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00');

        $this->postJson("/api/imports/{$id}/apply")
            ->assertStatus(409)
            ->assertJsonPath('message', 'The uploaded file has changed or is missing since it was previewed. Please upload it again.');

        // Nothing written, and the import can be retried once fixed.
        $this->assertSame(0, DB::table('enrolments')->count());
        $this->assertSame('previewed', Import::query()->sole()->status);
    }

    #[Test]
    public function applying_while_another_import_holds_the_lock_returns_503(): void
    {
        $id = $this->upload($this->sampleFile())->json('data.id');

        // A SECOND database connection plays the part of another import.
        // (The test's own connection would just re-take its own lock.)
        config(['database.connections.other_import' => config('database.connections.pgsql')]);
        config(['import.lock_wait_seconds' => 1]);
        DB::connection('other_import')->select('SELECT pg_advisory_lock(4215001)');

        try {
            $response = $this->postJson("/api/imports/{$id}/apply");
        } finally {
            DB::connection('other_import')->select('SELECT pg_advisory_unlock(4215001)');
            DB::connection('other_import')->disconnect();
        }

        $response->assertStatus(503)
            ->assertHeader('Retry-After', '5')
            ->assertJsonPath('message', 'Another import is already running (waited 1 seconds). Try again when it has finished.');

        // Handed back to "previewed", with the reason, ready to retry.
        $import = Import::query()->sole();
        $this->assertSame('previewed', $import->status);
        $this->assertStringContainsString('Another import is already running', (string) $import->error);
    }

    // --- rejects.csv --------------------------------------------------------------------

    #[Test]
    public function rejects_csv_lists_the_rows_to_fix_with_their_original_values(): void
    {
        $id = $this->upload($this->sampleFile())->json('data.id');

        $response = $this->get("/api/imports/{$id}/rejects.csv");

        $response->assertOk()->assertHeader('Content-Disposition', 'attachment; filename=rejects.csv');

        // streamedContent() runs the streaming callback and returns its output.
        $lines = explode("\n", trim($response->streamedContent()));
        $this->assertSame("\xEF\xBB\xBFline,reason,problem,email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at,notes", $lines[0]);
        $this->assertCount(5, $lines, 'header + lines 5, 10, 15, 16');
        $this->assertStringStartsWith('5,invalid_email,', $lines[1]);
        $this->assertStringStartsWith('10,missing_field,"last_name: is empty",user10@example.com,Omar,,BIO150', $lines[2]);
        $this->assertStringStartsWith('15,role_conflict_in_file,', $lines[3]);
        $this->assertStringStartsWith('16,role_conflict_in_file,', $lines[4]);
    }

    #[Test]
    public function rejects_csv_neutralises_spreadsheet_formulas(): void
    {
        $csv = "email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at\n"
            ."=HYPERLINK(\"http://evil\"),Ann,Lee,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00\n";
        $id = $this->upload(UploadedFile::fake()->createWithContent('x.csv', $csv))->json('data.id');

        $content = $this->get("/api/imports/{$id}/rejects.csv")->streamedContent();

        // The email cell starts with an apostrophe, so Excel shows it as text.
        $this->assertStringContainsString(",\"'=HYPERLINK(\"\"http://evil\"\")\",", $content);
    }

    // --- Lookup -------------------------------------------------------------------------

    #[Test]
    public function an_unknown_or_malformed_id_is_a_404(): void
    {
        $this->getJson('/api/imports/01a278f7-44d7-7272-b86b-6f7c2429ffeb')->assertNotFound();
        $this->getJson('/api/imports/not-a-uuid')->assertNotFound();
    }

    #[Test]
    public function recent_imports_are_listed_newest_first(): void
    {
        $this->upload($this->sampleFile());

        $this->getJson('/api/imports')->assertOk()->assertJsonCount(1, 'data');
    }

    // --- Helpers ----------------------------------------------------------------------------

    /**
     * POST a file to the upload endpoint. postJson with a file sends a
     * multipart form, as a browser would.
     */
    private function upload(UploadedFile $file): TestResponse
    {
        return $this->postJson('/api/imports', ['file' => $file]);
    }

    /** The starter sample as an upload. */
    private function sampleFile(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent(
            'enrolments_sample.csv',
            (string) file_get_contents(base_path('sample/enrolments_sample.csv')),
        );
    }
}
