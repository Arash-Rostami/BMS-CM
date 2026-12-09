<?php

namespace App\Http\Controllers;

use App\Services\Search\SearchAuditor;
use App\Services\Search\SearchLinkService;
use App\Services\Search\SearchService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SearchController extends Controller
{
    public function __construct(private readonly SearchService $search) {}

    public function spotlight(Request $request): JsonResponse
    {
        $term = mb_substr($this->string($request, 'q'), 0, 100);

        if (mb_strlen($term) < 2) {
            return response()->json($this->search->emptyResponse());
        }

        $type = $this->string($request, 'type');

        return response()->json(
            $this->search->search($term, isset(SearchLinkService::TYPES[$type]) ? $type : null)
        );
    }

    public function chain(Request $request): JsonResponse
    {
        [$type, $id] = $this->anchor($request);

        return response()->json(
            $this->valid($type, $id) ? $this->search->chain($type, $id) : ['anchor' => null, 'chain' => []]
        );
    }

    public function history(Request $request): JsonResponse
    {
        [$type, $id] = $this->anchor($request);

        return response()->json(
            $this->valid($type, $id) ? $this->search->history($type, $id) : ['rows' => []]
        );
    }

    public function audit(Request $request): JsonResponse
    {
        $check = $this->string($request, 'check');

        if (! in_array($check, SearchAuditor::CHECKS, true)) {
            return response()->json(['message' => __('dashboard/strings.search_audit_error')], 422);
        }

        $result = $this->search->audit($check);

        return $result === null
            ? response()->json(['message' => __('dashboard/strings.search_audit_forbidden')], 403)
            : response()->json($result);
    }

    public function link(Request $request, SearchLinkService $links): JsonResponse
    {
        [$type, $id] = $this->anchor($request);

        $result = $links->link(
            $this->string($request, 'action'),
            $this->positiveId($request->input('ro_id')),
            $type,
            $id,
        );

        return response()->json($result['body'], $result['status']);
    }

    private function string(Request $request, string $key): string
    {
        $value = $request->input($key);

        return is_string($value) ? trim($value) : '';
    }

    private function anchor(Request $request): array
    {
        return [$this->string($request, 'type'), $this->positiveId($request->input('id'))];
    }

    private function valid(string $type, int $id): bool
    {
        return $type !== '' && $id > 0;
    }

    private function positiveId(mixed $id): int
    {
        return (is_int($id) || is_string($id)) && preg_match('/^[1-9]\d{0,17}$/', (string) $id) ? (int) $id : 0;
    }
}
