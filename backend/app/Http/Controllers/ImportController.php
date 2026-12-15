<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Resources\ImportResource;
use App\Import\Action;
use App\Import\ImportService;
use App\Import\Reason;
use App\Models\Import;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The HTTP API for the web UI. Every method is thin: check the request,
 * call ImportService, shape the response. The import logic itself is shared
 * with the CLI.
 *
 * Errors: request validation failures become 422 responses automatically.
 * Import errors (bad file, busy, already applied) are turned into responses
 * in bootstrap/app.php, so they don't need try/catch here.
 */
final class ImportController extends Controller
{
    /** Default and maximum rows per page in the preview. */
    private const int DEFAULT_PER_PAGE = 100;

    private const int MAX_PER_PAGE = 500;

    /** Biggest upload accepted, in kilobytes (100 MB; php.ini allows the same). */
    private const int MAX_UPLOAD_KB = 102_400;

    /**
     * Laravel's container creates the controller and passes in the service.
     */
    public function __construct(private readonly ImportService $imports) {}

    /** GET /api/imports: the 20 most recent imports, newest first. */
    public function index(): AnonymousResourceCollection
    {
        return ImportResource::collection(Import::query()->latest()->limit(20)->get());
    }

    /**
     * POST /api/imports (multipart form, field "file"): upload and preview.
     * Responds 201 Created with the import and its preview totals.
     */
    public function store(Request $request): JsonResponse
    {
        // validate() returns 422 with a message per field if the rules fail.
        // The file type isn't checked here: browsers report CSV files under
        // many different MIME types. The CSV reader checks the content instead.
        $request->validate([
            'file' => ['required', 'file', 'max:'.self::MAX_UPLOAD_KB],
        ]);

        /** @var UploadedFile $file */
        $file = $request->file('file');

        $import = $this->imports->upload((string) $file->getRealPath(), $file->getClientOriginalName());

        return (new ImportResource($import))->response()->setStatusCode(201);
    }

    /**
     * GET /api/imports/{id}. "Import $import" is route model binding:
     * Laravel loads the Import with the id from the URL, or responds 404.
     */
    public function show(Import $import): ImportResource
    {
        return new ImportResource($import);
    }

    /**
     * GET /api/imports/{id}/rows?action=skip,conflict&reason=invalid_email&page=1&per_page=100
     *
     * One page of classified rows. "action" takes one or more actions,
     * comma-separated.
     */
    public function rows(Request $request, Import $import): JsonResponse
    {
        // Turn "skip,conflict" into ['skip', 'conflict'] so each value can be
        // checked by the validation rules below.
        $action = $request->query('action');
        if (is_string($action) && $action !== '') {
            $request->merge(['action' => explode(',', $action)]);
        }

        $valid = $request->validate([
            'action' => ['sometimes', 'array'],
            // Rule::enum: the value must be one of the enum's values.
            'action.*' => [Rule::enum(Action::class)],
            'reason' => ['sometimes', 'nullable', Rule::enum(Reason::class)],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:'.self::MAX_PER_PAGE],
        ], [
            // Custom messages that say what IS allowed. (":input" is the
            // value the client sent.)
            'action.*' => "Unknown action ':input'. Allowed: ".implode(', ', array_column(Action::cases(), 'value')).'.',
            'reason' => "Unknown reason ':input'. Allowed: ".implode(', ', array_column(Reason::cases(), 'value')).'.',
        ]);

        $page = $this->imports->rows(
            $import,
            array_map(static fn (string $a): Action => Action::from($a), $valid['action'] ?? []),
            isset($valid['reason']) ? Reason::from($valid['reason']) : null,
            (int) ($valid['page'] ?? 1),
            (int) ($valid['per_page'] ?? self::DEFAULT_PER_PAGE),
        );

        return response()->json([
            'data' => $page->items(),
            'meta' => [
                'page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'last_page' => $page->lastPage(),
            ],
        ]);
    }

    /**
     * GET /api/imports/{id}/deletions?page=1&per_page=100
     *
     * The stored enrolments the file leaves out: deleted on apply (or kept,
     * when the stored version is newer than the file).
     */
    public function deletions(Request $request, Import $import): JsonResponse
    {
        $valid = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:'.self::MAX_PER_PAGE],
        ]);

        $page = $this->imports->deletions(
            $import,
            (int) ($valid['page'] ?? 1),
            (int) ($valid['per_page'] ?? self::DEFAULT_PER_PAGE),
        );

        return response()->json([
            'data' => $page->items(),
            'meta' => [
                'page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'last_page' => $page->lastPage(),
            ],
        ]);
    }

    /** POST /api/imports/{id}/apply: write the import. Responds with the result totals. */
    public function apply(Import $import): ImportResource
    {
        return new ImportResource($this->imports->apply($import));
    }

    /**
     * GET /api/imports/{id}/rejects.csv: download the rows that need fixing.
     *
     * streamDownload sends the file as it's written, instead of building it
     * in memory first. The Content-Disposition header (set by streamDownload)
     * makes the browser save it as "rejects.csv".
     */
    public function rejects(Import $import): StreamedResponse
    {
        return response()->streamDownload(function () use ($import): void {
            $out = fopen('php://output', 'wb');
            if ($out === false) {
                return;
            }
            // A UTF-8 byte-order mark, so Excel shows accented names correctly.
            // (Our own reader strips it again if the file is re-uploaded.)
            fwrite($out, "\xEF\xBB\xBF");
            $this->imports->writeRejects($import, $out);
            fclose($out);
        }, 'rejects.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
