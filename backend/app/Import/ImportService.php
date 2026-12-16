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

final class ImportService
{
    private const string UPLOAD_DIR = 'imports';

    private const int REJECTS_CHUNK = 1000;

    public function __construct(
        private readonly Importer $importer,
        private readonly Connection $db,
        private readonly FilesystemFactory $files,
    ) {}

    public function upload(string $uploadedPath, string $originalName): Import
    {
        $import = new Import;
        $import->id = $import->newUniqueId();
        $storedPath = self::UPLOAD_DIR.'/'.$import->id.'.csv';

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

        $this->db->transaction(function () use ($import, $buffer): void {
            $import->save();
            $buffer->saveTo($this->db, $import->id);
        });

        return $import;
    }

    public function apply(Import $import): Import
    {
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

            if (! is_file($path) || hash_file('sha256', $path) !== $import->file_sha256) {
                throw new ImportException('The uploaded file has changed or is missing since it was previewed. Please upload it again.');
            }

            $report = $this->importer->apply($path, $buffer->add(...), $buffer->addDeletion(...));
        } catch (Throwable $e) {
            Import::query()->whereKey($import->id)->update([
                'status' => Import::STATUS_PREVIEWED,
                'error' => $e instanceof ImportException ? $e->getMessage() : 'The import failed because of a server error.',
                'updated_at' => now(),
            ]);
            throw $e;
        }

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

        return $import->fresh() ?? $import;
    }

    public function rows(Import $import, array $actions, ?Reason $reason, int $page, int $perPage): LengthAwarePaginator
    {
        $query = $this->db->table('import_rows')
            ->where('import_id', $import->id)
            ->orderBy('line');

        $query->when($actions !== [], fn ($q) => $q->whereIn('action', array_map(static fn (Action $a): string => $a->value, $actions)));
        $query->when($reason !== null, fn ($q) => $q->where('reason', $reason?->value));

        $paginator = $query->paginate($perPage, ['line', 'action', 'reason', 'message', 'raw'], 'page', $page);

        $paginator->through(static fn (object $row): array => [
            'line' => (int) $row->line,
            'action' => $row->action,
            'reason' => $row->reason,
            'message' => $row->message,
            'raw' => json_decode($row->raw, true, flags: JSON_THROW_ON_ERROR),
        ]);

        return $paginator;
    }

    public function deletions(Import $import, int $page, int $perPage): LengthAwarePaginator
    {
        $paginator = $this->db->table('import_deletions')
            ->where('import_id', $import->id)
            ->orderBy('position')
            ->paginate($perPage, ['email', 'first_name', 'last_name', 'course_code', 'role', 'status', 'deleted', 'removes_person', 'message'], 'page', $page);

        $paginator->through(static fn (object $row): array => (array) $row);

        return $paginator;
    }

    public function writeRejects(Import $import, $out): void
    {
        $columns = $import->columns;
        fputcsv($out, ['line', 'reason', 'problem', ...$columns], escape: '');

        $validationReasons = array_values(array_map(
            static fn (Reason $r): string => $r->value,
            array_filter(Reason::cases(), static fn (Reason $r): bool => $r->isValidationFailure()),
        ));

        $lastLine = 0;
        do {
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
                $raw = json_decode($row->raw, true, flags: JSON_THROW_ON_ERROR);
                $values = array_map(static fn (string $column): string => $raw[$column] ?? '', $columns);

                fputcsv($out, array_map(self::neutraliseFormula(...), [(string) $row->line, $row->reason, $row->message, ...$values]), escape: '');
                $lastLine = (int) $row->line;
            }
        } while (count($rows) === self::REJECTS_CHUNK);
    }

    private static function neutraliseFormula(string $value): string
    {
        return preg_match('/^[=+\-@\t\r]/', $value) === 1 ? "'".$value : $value;
    }

    private function disk(): Filesystem
    {
        return $this->files->disk('local');
    }
}
