<?php

declare(strict_types=1);

namespace App\Import;

use App\Import\Store\ResultBuffer;
use App\Models\Import;
use Illuminate\Contracts\Filesystem\Factory as FilesystemFactory;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Connection;
use Throwable;

/**
 * Imports that span several requests (the web UI and the HTTP API):
 *
 *   upload()        store the file, preview it, save the preview  -> Import "previewed"
 *   rows()          page through the saved rows, with filters
 *   deletions()     page through the stored enrolments the file leaves out
 *   apply()         re-run the import for real, save the results  -> Import "applied"
 *   writeRejects()  write rejects.csv: the rows the user must fix
 *
 * All the import logic stays in Importer. This class only adds what HTTP
 * needs: keeping the file between requests, saving results, and making
 * sure an import is applied at most once.
 *
 * NOTE ON APPLY: apply() does not replay the saved preview. It runs the
 * whole import again on the stored file, under the import lock, against
 * the database as it is NOW. If someone else changed the data since the
 * preview, the result reflects that, and the saved rows are replaced by
 * what really happened.
 */
final class ImportService
{
    /** Folder on the "local" disk (storage/app/private) where uploads are kept. */
    private const string UPLOAD_DIR = 'imports';

    /** Rows per round trip when writing rejects.csv. */
    private const int REJECTS_CHUNK = 1000;

    public function __construct(
        private readonly Importer $importer,
        private readonly Connection $db,
        private readonly FilesystemFactory $files,
    ) {}

    /**
     * Keep an uploaded file and preview it.
     *
     * @param  string  $uploadedPath  Where PHP put the upload (a temporary file).
     * @param  string  $originalName  The file's name on the user's computer.
     *
     * @throws ImportFileException If the file can't be imported at all.
     *                             Nothing is kept in that case.
     */
    public function upload(string $uploadedPath, string $originalName): Import
    {
        // Choose the id first, so the stored file can be named after it.
        $import = new Import;
        $import->id = $import->newUniqueId();
        $storedPath = self::UPLOAD_DIR.'/'.$import->id.'.csv';

        // Copy the upload into storage as a stream (no need to load it into memory).
        $source = fopen($uploadedPath, 'rb');
        if ($source === false) {
            throw new ImportFileException('The uploaded file could not be read.');
        }
        $this->disk()->writeStream($storedPath, $source);
        if (is_resource($source)) {
            fclose($source);
        }

        $absolutePath = $this->disk()->path($storedPath);
        $buffer = new ResultBuffer;

        try {
            $report = $this->importer->preview($absolutePath, $buffer->add(...), $buffer->addDeletion(...));
        } catch (Throwable $e) {
            // A file we can't preview is no use to keep.
            $this->disk()->delete($storedPath);
            throw $e;
        }

        $import->fill([
            'original_filename' => $originalName,
            'stored_path' => $storedPath,
            'file_sha256' => (string) hash_file('sha256', $absolutePath),
            'file_size' => (int) filesize($absolutePath),
            'columns' => $report->columns,
            'status' => Import::STATUS_PREVIEWED,
            'preview_counts' => $report->counts,
            'preview_deletions' => $report->deletions,
        ]);

        // The import and its rows are saved together, or not at all.
        $this->db->transaction(function () use ($import, $buffer): void {
            $import->save();
            $buffer->saveTo($this->db, $import->id);
        });

        return $import;
    }

    /**
     * Apply a previewed import.
     *
     * @throws ImportStateException If it's already applied or being applied.
     * @throws ImportBusyException If another import holds the lock too long.
     * @throws ImportException If the stored file has changed or gone missing.
     */
    public function apply(Import $import): Import
    {
        // Claim the import: switch it from "previewed" to "applying" in ONE
        // statement that only matches while it's still "previewed". If two
        // requests race (a double-click), only one of them changes a row;
        // the other sees 0 and is refused. No separate "check, then set"
        // step that both could pass at the same time.
        $claimed = Import::query()
            ->whereKey($import->id)
            ->where('status', Import::STATUS_PREVIEWED)
            ->update(['status' => Import::STATUS_APPLYING, 'error' => null, 'updated_at' => now()]);

        if ($claimed === 0) {
            throw ImportStateException::cannotApply((string) Import::query()->whereKey($import->id)->value('status'));
        }

        $buffer = new ResultBuffer;

        try {
            $path = $this->disk()->path($import->stored_path);

            // Apply exactly the file that was previewed, byte for byte.
            if (! is_file($path) || hash_file('sha256', $path) !== $import->file_sha256) {
                throw new ImportException('The uploaded file has changed or is missing since it was previewed. Please upload it again.');
            }

            $report = $this->importer->apply($path, $buffer->add(...), $buffer->addDeletion(...));
        } catch (Throwable $e) {
            // The import was rolled back, so hand the import back to
            // "previewed" so the user can try again. Keep the reason.
            Import::query()->whereKey($import->id)->update([
                'status' => Import::STATUS_PREVIEWED,
                'error' => $e instanceof ImportException ? $e->getMessage() : 'The import failed because of a server error.',
                'updated_at' => now(),
            ]);
            throw $e;
        }

        // The data is committed. Swap the preview's rows and deletions for
        // the actual results.
        $this->db->transaction(function () use ($import, $buffer, $report): void {
            $this->db->table('import_rows')->where('import_id', $import->id)->delete();
            $this->db->table('import_deletions')->where('import_id', $import->id)->delete();
            $buffer->saveTo($this->db, $import->id);

            Import::query()->whereKey($import->id)->update([
                'status' => Import::STATUS_APPLIED,
                'result_counts' => json_encode($report->counts, JSON_THROW_ON_ERROR),
                'result_deletions' => json_encode($report->deletions, JSON_THROW_ON_ERROR),
                'applied_at' => now(),
                'updated_at' => now(),
            ]);
        });

        // fresh() reloads the model from the database.
        return $import->fresh() ?? $import;
    }

    /**
     * One page of an import's rows, optionally filtered.
     *
     * @param  list<Action>  $actions  Only these actions (empty = all).
     * @param  Reason|null  $reason  Only this reason (null = all).
     * @return LengthAwarePaginator<int, array{line: int, action: string, reason: string, message: string, raw: array<string, string>}>
     */
    public function rows(Import $import, array $actions, ?Reason $reason, int $page, int $perPage): LengthAwarePaginator
    {
        $query = $this->db->table('import_rows')
            ->where('import_id', $import->id)
            ->orderBy('line');

        // when(condition, fn) adds the clause only if the condition is truthy.
        $query->when($actions !== [], fn ($q) => $q->whereIn('action', array_map(static fn (Action $a): string => $a->value, $actions)));
        $query->when($reason !== null, fn ($q) => $q->where('reason', $reason?->value));

        // paginate() runs two queries: count(*) for the total, and the page itself.
        $paginator = $query->paginate($perPage, ['line', 'action', 'reason', 'message', 'raw'], 'page', $page);

        // Turn each database row (an object, raw as JSON text) into a plain array.
        $paginator->through(static fn (object $row): array => [
            'line' => (int) $row->line,
            'action' => $row->action,
            'reason' => $row->reason,
            'message' => $row->message,
            'raw' => json_decode($row->raw, true, flags: JSON_THROW_ON_ERROR),
        ]);

        return $paginator;
    }

    /**
     * One page of the stored enrolments the file leaves out (deleted, or
     * kept because newer), ordered by email and course.
     *
     * @return LengthAwarePaginator<int, array<string, string|bool>>
     */
    public function deletions(Import $import, int $page, int $perPage): LengthAwarePaginator
    {
        $paginator = $this->db->table('import_deletions')
            ->where('import_id', $import->id)
            ->orderBy('position')
            ->paginate($perPage, ['email', 'first_name', 'last_name', 'course_code', 'role', 'status', 'deleted', 'removes_person', 'message'], 'page', $page);

        // Database rows are objects; the API returns plain arrays.
        $paginator->through(static fn (object $row): array => (array) $row);

        return $paginator;
    }

    /**
     * Write rejects.csv: the rows the user needs to fix, in line order.
     * Those are the rows that failed validation, and role conflicts.
     * Duplicate and stale rows are left out: they're ignored by design and
     * need no fixing.
     *
     * Layout: line, reason, problem, then the file's own columns in the
     * original order, with the original values. The importer ignores extra
     * columns, so a user can fix the values in this file and upload it as-is.
     *
     * Rows are read in chunks of REJECTS_CHUNK and written straight out, so
     * a huge rejects file never sits in memory.
     *
     * @param  resource  $out  Where to write (e.g. php://output).
     */
    public function writeRejects(Import $import, $out): void
    {
        $columns = $import->columns;
        // escape: '' writes standard CSV (quotes doubled, no backslash escaping).
        fputcsv($out, ['line', 'reason', 'problem', ...$columns], escape: '');

        $validationReasons = array_values(array_map(
            static fn (Reason $r): string => $r->value,
            array_filter(Reason::cases(), static fn (Reason $r): bool => $r->isValidationFailure()),
        ));

        $lastLine = 0;
        do {
            // "Keyset" pagination: continue after the last line we saw. Unlike
            // OFFSET, it stays fast however deep into the file we are.
            $rows = $this->db->table('import_rows')
                ->where('import_id', $import->id)
                ->where('line', '>', $lastLine)
                ->where(static function ($q) use ($validationReasons): void {
                    $q->where('action', Action::Conflict->value)
                        ->orWhere(static fn ($q) => $q->where('action', Action::Skip->value)->whereIn('reason', $validationReasons));
                })
                ->orderBy('line')
                ->limit(self::REJECTS_CHUNK)
                ->get(['line', 'reason', 'message', 'raw']);

            foreach ($rows as $row) {
                /** @var array<string, string> $raw */
                $raw = json_decode($row->raw, true, flags: JSON_THROW_ON_ERROR);
                $values = array_map(static fn (string $column): string => $raw[$column] ?? '', $columns);

                fputcsv($out, array_map(self::neutraliseFormula(...), [(string) $row->line, $row->reason, $row->message, ...$values]), escape: '');
                $lastLine = (int) $row->line;
            }
        } while (count($rows) === self::REJECTS_CHUNK);
    }

    /**
     * Stop spreadsheet apps from running cell values as formulas.
     *
     * rejects.csv contains whatever was in the uploaded file. Excel treats a
     * cell starting with =, +, - or @ as a formula, and a malicious one could
     * leak data or run commands ("CSV injection"). Prefixing an apostrophe
     * makes the spreadsheet show it as plain text. (The importer would never
     * accept such values anyway, so nothing valid is changed.)
     */
    private static function neutraliseFormula(string $value): string
    {
        return preg_match('/^[=+\-@\t\r]/', $value) === 1 ? "'".$value : $value;
    }

    /** The "local" disk: storage/app/private (a temporary folder in tests). */
    private function disk(): Filesystem
    {
        return $this->files->disk('local');
    }
}
