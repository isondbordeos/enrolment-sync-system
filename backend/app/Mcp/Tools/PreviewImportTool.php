<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Import\Action;
use App\Import\ImportService;
use App\Import\PreviewTokens;
use App\Mcp\Tool;
use App\Mcp\ToolResult;

/**
 * preview_import: check a CSV against the database without writing
 * anything, and issue the token that apply_import requires.
 *
 * It uses the same ImportService as the web UI's upload, so the preview is
 * also saved as an import and appears in the web UI's recent imports.
 */
final class PreviewImportTool implements Tool
{
    use FileArgument;

    /** How many problem rows to include in the answer (the web UI has them all). */
    private const int PROBLEM_ROWS = 20;

    public function __construct(
        private readonly ImportService $imports,
        private readonly PreviewTokens $tokens,
        private readonly int $tokenTtlMinutes,
        private readonly ?string $frontendUrl,
    ) {}

    public function name(): string
    {
        return 'preview_import';
    }

    public function description(): string
    {
        return 'Preview an enrolment CSV import without changing anything. Classifies every row as '
            .'create, update, unchanged, skip or conflict with a reason, lists rows with problems, and lists '
            .'stored enrolments the file leaves out, which applying would DELETE. '
            .'Returns a token: apply_import needs it to apply this exact file. Show the preview to the '
            .'user and get their confirmation before applying.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => ['file' => self::fileSchema()],
            'required' => ['file'],
            'additionalProperties' => false,
        ];
    }

    public function annotations(): array
    {
        // readOnlyHint: it changes no enrolments (it only saves the preview).
        return ['title' => 'Preview enrolment import', 'readOnlyHint' => true, 'openWorldHint' => false];
    }

    public function call(array $arguments): ToolResult
    {
        $path = $this->file($arguments);

        $import = $this->imports->upload($path, basename($path));
        $token = $this->tokens->issue($import);

        // The rows that won't be applied, with why: the part a person must look at.
        $page = $this->imports->rows($import, [Action::Skip, Action::Conflict], null, 1, self::PROBLEM_ROWS);
        $problems = array_map(static fn (array $row): array => [
            'line' => $row['line'],
            'action' => $row['action'],
            'reason' => $row['reason'],
            'message' => $row['message'],
        ], $page->items());

        $webUrl = $this->frontendUrl ? rtrim($this->frontendUrl, '/').'/#/imports/'.$import->id : null;
        $expiresAt = $import->created_at->copy()->addMinutes($this->tokenTtlMinutes);
        $counts = $import->preview_counts;

        // --- The text the agent reads --------------------------------------------
        $lines = [sprintf('Preview of %s: %d rows. Nothing has been written.', $import->original_filename, array_sum($counts)), ''];
        foreach (Action::cases() as $action) {
            $lines[] = sprintf('  %-10s %d', $action->value, $counts[$action->value] ?? 0);
        }

        if ($page->total() > 0) {
            $lines[] = '';
            $lines[] = sprintf('Rows that will not be applied (%d%s):', $page->total(), $page->total() > count($problems) ? ', first '.count($problems).' shown' : '');
            foreach ($problems as $p) {
                $lines[] = sprintf('  line %d: %s %s: %s', $p['line'], $p['action'], $p['reason'], $p['message']);
            }
        }

        // Stored enrolments the file leaves out. Deleting is the part most
        // worth a human's attention, so it gets its own clearly worded section.
        $deletionCounts = $import->preview_deletions;
        $deletionPage = $this->imports->deletions($import, 1, self::PROBLEM_ROWS);
        $deletions = $deletionPage->items();
        if ($deletionPage->total() > 0) {
            $lines[] = '';
            $lines[] = sprintf(
                'Stored enrolments NOT in this file: %d would be DELETED%s, %d kept because the stored version is newer%s:',
                $deletionCounts['delete'],
                $deletionCounts['people'] > 0 ? " (and {$deletionCounts['people']} people with nothing left)" : '',
                $deletionCounts['kept'],
                $deletionPage->total() > count($deletions) ? ', first '.count($deletions).' shown' : '',
            );
            foreach ($deletions as $d) {
                $lines[] = sprintf('  %s %s %s (%s): %s', $d['deleted'] ? 'delete' : 'keep', $d['email'], $d['course_code'], $d['role'], $d['message']);
            }
        }

        if ($webUrl !== null) {
            $lines[] = '';
            $lines[] = "Full preview in the web UI: {$webUrl}";
        }

        $lines[] = '';
        $lines[] = sprintf(
            'To apply, call apply_import with this file and the token below (single use, valid until %s UTC). '
            .'Show this preview to the user and get their confirmation first.',
            $expiresAt->utc()->format('Y-m-d H:i'),
        );
        $lines[] = "token: {$token}";

        return new ToolResult(implode("\n", $lines), [
            'import_id' => $import->id,
            'file' => $path,
            'total' => array_sum($counts),
            'counts' => $counts,
            'problems_total' => $page->total(),
            'problems' => $problems,
            'deletions' => $deletionCounts,
            'deletions_list' => $deletions,
            'web_url' => $webUrl,
            'token' => $token,
            'token_expires_at' => $expiresAt->utc()->toIso8601String(),
        ]);
    }
}
