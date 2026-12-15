<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One uploaded file in the web UI, and where it is in its life:
 * previewed -> applying -> applied.
 *
 * An Eloquent "model" maps a database table to a PHP class: Import::find($id)
 * loads a row, $import->status reads a column, $import->save() writes it
 * back. The table is "imports" (Laravel's plural of the class name).
 *
 * The properties below are documented for code editors and static analysis.
 * Eloquent creates them from the table's columns at runtime.
 *
 * @property string $id
 * @property string $original_filename
 * @property string $stored_path
 * @property string $file_sha256
 * @property int $file_size
 * @property list<string> $columns
 * @property string $status
 * @property array<string, int> $preview_counts
 * @property array<string, int>|null $result_counts
 * @property array{delete: int, kept: int, people: int} $preview_deletions
 * @property array{delete: int, kept: int, people: int}|null $result_deletions
 * @property string|null $error
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property Carbon|null $applied_at
 */
final class Import extends Model
{
    // HasUuids: give each new row a UUID primary key automatically.
    use HasUuids;

    public const string STATUS_PREVIEWED = 'previewed';

    public const string STATUS_APPLYING = 'applying';

    public const string STATUS_APPLIED = 'applied';

    /**
     * Columns that may be set with Import::create([...]) / ->fill([...]).
     * Listing them guards against "mass assignment" of unexpected columns.
     *
     * @var list<string>
     */
    protected $fillable = [
        'original_filename',
        'stored_path',
        'file_sha256',
        'file_size',
        'columns',
        'status',
        'preview_counts',
        'result_counts',
        'preview_deletions',
        'result_deletions',
        'error',
        'applied_at',
    ];

    /**
     * "Casts" convert column values when reading and writing: the JSONB
     * columns become PHP arrays, applied_at becomes a date object.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'columns' => 'array',
            'preview_counts' => 'array',
            'result_counts' => 'array',
            'preview_deletions' => 'array',
            'result_deletions' => 'array',
            'file_size' => 'integer',
            'applied_at' => 'datetime',
        ];
    }
}
