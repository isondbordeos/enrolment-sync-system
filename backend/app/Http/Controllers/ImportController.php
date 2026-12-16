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
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class ImportController extends Controller
{
    private const int DEFAULT_PER_PAGE = 100;

    private const int MAX_PER_PAGE = 500;

    private const int MAX_UPLOAD_KB = 102_400;

    public function __construct(private readonly ImportService $imports) {}

    public function index(): AnonymousResourceCollection
    {
        return ImportResource::collection(Import::query()->latest()->limit(20)->get());
    }

    public function store(Request $request): JsonResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'max:'.self::MAX_UPLOAD_KB],
        ]);

        $file = $request->file('file');

        $import = $this->imports->upload((string) $file->getRealPath(), $file->getClientOriginalName());

        return (new ImportResource($import))->response()->setStatusCode(201);
    }

    public function show(Import $import): ImportResource
    {
        return new ImportResource($import);
    }

    public function rows(Request $request, Import $import): JsonResponse
    {
        $action = $request->query('action');
        if (is_string($action) && $action !== '') {
            $request->merge(['action' => explode(',', $action)]);
        }

        $valid = $request->validate([
            'action' => ['sometimes', 'array'],
            'action.*' => [Rule::enum(Action::class)],
            'reason' => ['sometimes', 'nullable', Rule::enum(Reason::class)],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:'.self::MAX_PER_PAGE],
        ], [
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

    public function apply(Import $import): ImportResource
    {
        return new ImportResource($this->imports->apply($import));
    }

    public function rejects(Import $import): StreamedResponse
    {
        return response()->streamDownload(function () use ($import): void {
            $out = fopen('php://output', 'wb');
            if ($out === false) {
                return;
            }
            fwrite($out, "\xEF\xBB\xBF");
            $this->imports->writeRejects($import, $out);
            fclose($out);
        }, 'rejects.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
