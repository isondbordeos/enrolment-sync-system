<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Import\Action;
use App\Import\ImportService;
use App\Import\PreviewTokens;
use App\Mcp\Tool;
use App\Mcp\ToolError;
use App\Mcp\ToolResult;

/**
 * apply_import: write a previewed file to the database.
 *
 * Refuses without a valid token from preview_import for this exact file
 * (see PreviewTokens). Like the web UI's apply, it re-runs the import
 * against the database as it is now, under the import lock, and reports
 * what really happened.
 */
final class ApplyImportTool implements Tool
{
    use FileArgument;

    public function __construct(
        private readonly ImportService $imports,
        private readonly PreviewTokens $tokens,
    ) {}

    public function name(): string
    {
        return 'apply_import';
    }

    public function description(): string
    {
        return 'Apply an enrolment CSV import that was previewed with preview_import. Requires the token '
            .'preview_import returned for this exact, unchanged file. Only call this after the user has '
            .'seen the preview and agreed. Creates and updates enrolments; never deletes.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'file' => self::fileSchema(),
                'token' => ['type' => 'string', 'description' => 'The token returned by preview_import for this file.'],
            ],
            'required' => ['file', 'token'],
            'additionalProperties' => false,
        ];
    }

    public function annotations(): array
    {
        // It writes (not read-only), but only adds and updates, never deletes
        // (not destructive), and applying the same file again changes nothing
        // (idempotent).
        return ['title' => 'Apply enrolment import', 'readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false];
    }

    public function call(array $arguments): ToolResult
    {
        $token = $arguments['token'] ?? null;
        if (! is_string($token) || $token === '') {
            throw new ToolError('The "token" argument is required. Run preview_import on the file first: it returns the token.');
        }
        $path = $this->file($arguments);

        // Throws PreviewTokenException (shown to the agent) if refused.
        $import = $this->tokens->verify($token, $path);
        $applied = $this->imports->apply($import);

        $counts = $applied->result_counts ?? [];
        $written = ($counts['create'] ?? 0) + ($counts['update'] ?? 0);

        $lines = [sprintf('Applied %s: %d enrolments written.', $applied->original_filename, $written), ''];
        foreach (Action::cases() as $action) {
            $lines[] = sprintf('  %-10s %d', $action->value, $counts[$action->value] ?? 0);
        }
        // != (not !==): equal if they have the same keys and values in any
        // order. JSONB columns don't keep key order, so order can differ.
        if ($counts != $applied->preview_counts) {
            $lines[] = '';
            $lines[] = 'The result differs from the preview: the database changed between preview and apply. The figures above are what actually happened.';
        }

        return new ToolResult(implode("\n", $lines), [
            'import_id' => $applied->id,
            'counts' => $counts,
            'preview_counts' => $applied->preview_counts,
            'written' => $written,
        ]);
    }
}
