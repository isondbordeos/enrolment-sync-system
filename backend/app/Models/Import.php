<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

final class Import extends Model
{
    use HasUuids;

    public const string STATUS_PREVIEWED = 'previewed';

    public const string STATUS_APPLYING = 'applying';

    public const string STATUS_APPLIED = 'applied';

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
