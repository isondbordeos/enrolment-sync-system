<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class ImportResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $import = $this->resource;

        return [
            'id' => $import->id,
            'filename' => $import->original_filename,
            'status' => $import->status,
            'columns' => $import->columns,
            'preview' => [
                'total' => array_sum($import->preview_counts),
                'counts' => $import->preview_counts,
                'deletions' => $import->preview_deletions,
            ],
            'result' => $import->result_counts === null ? null : [
                'total' => array_sum($import->result_counts),
                'counts' => $import->result_counts,
                'deletions' => $import->result_deletions ?? ['delete' => 0, 'kept' => 0, 'people' => 0],
            ],
            'error' => $import->error,
            'created_at' => $import->created_at->toIso8601String(),
            'applied_at' => $import->applied_at?->toIso8601String(),
            'links' => [
                'self' => url("/api/imports/{$import->id}"),
                'rows' => url("/api/imports/{$import->id}/rows"),
                'deletions' => url("/api/imports/{$import->id}/deletions"),
                'apply' => url("/api/imports/{$import->id}/apply"),
                'rejects' => url("/api/imports/{$import->id}/rejects.csv"),
            ],
        ];
    }
}
