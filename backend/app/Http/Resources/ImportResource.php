<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Import;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * How an Import looks in API responses.
 *
 * A "resource" class separates the JSON the API promises from the database
 * columns. Renaming a column later won't silently change the API, and
 * internal fields (like where the file is stored) are never exposed.
 *
 * Laravel wraps the result in {"data": {...}}.
 *
 * @property Import $resource
 */
final class ImportResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $import = $this->resource;

        return [
            'id' => $import->id,
            'filename' => $import->original_filename,
            'status' => $import->status,
            'columns' => $import->columns,
            // What the preview said would happen...
            'preview' => [
                'total' => array_sum($import->preview_counts),
                'counts' => $import->preview_counts,
            ],
            // ...and, once applied, what actually happened.
            'result' => $import->result_counts === null ? null : [
                'total' => array_sum($import->result_counts),
                'counts' => $import->result_counts,
            ],
            'error' => $import->error,
            'created_at' => $import->created_at->toIso8601String(),
            'applied_at' => $import->applied_at?->toIso8601String(),
            // Links to the follow-up endpoints, so a client doesn't have to
            // build URLs itself.
            'links' => [
                'self' => url("/api/imports/{$import->id}"),
                'rows' => url("/api/imports/{$import->id}/rows"),
                'apply' => url("/api/imports/{$import->id}/apply"),
                'rejects' => url("/api/imports/{$import->id}/rejects.csv"),
            ],
        ];
    }
}
