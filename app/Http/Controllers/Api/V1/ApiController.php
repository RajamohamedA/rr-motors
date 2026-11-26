<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Store;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Base for mobile API controllers.
 *
 * Response shape:
 *   success:   { "data": ... , "meta": {...}? , "message": "..."? }
 *   errors:    { "message": "...", "errors": {field: [..]}? }  (Laravel default)
 */
abstract class ApiController extends Controller
{
    protected function companyId(Request $request): int
    {
        return (int) $request->attributes->get('company_id');
    }

    protected function storeId(Request $request): int
    {
        return (int) $request->attributes->get('store_id');
    }

    protected function branch(Request $request): Store
    {
        return $request->attributes->get('store');
    }

    /** @return array{0:int,1:int} [companyId, storeId] */
    protected function context(Request $request): array
    {
        return [$this->companyId($request), $this->storeId($request)];
    }

    protected function ok(mixed $data, ?string $message = null, int $status = 200): JsonResponse
    {
        $body = ['data' => $data];

        if ($message !== null) {
            $body['message'] = $message;
        }

        return response()->json($body, $status);
    }

    protected function created(mixed $data, string $message): JsonResponse
    {
        return $this->ok($data, $message, 201);
    }

    /**
     * Paginated list with a mapper applied to every row.
     */
    protected function paginated(
        LengthAwarePaginator $page,
        callable $map,
        array $extraMeta = []
    ): JsonResponse {
        return response()->json([
            'data' => collect($page->items())->map($map)->values(),
            'meta' => array_merge([
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ], $extraMeta),
        ]);
    }

    protected function perPage(Request $request, int $default = 20): int
    {
        return max(1, min(100, (int) $request->query('per_page', $default)));
    }

    protected function money(mixed $value): float
    {
        return round((float) $value, 2);
    }

    /** 'Y-m-d' for a Carbon/DateTime or date string; null stays null. */
    protected function date(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        return substr((string) $value, 0, 10);
    }

    /** Ensure a record belongs to the request's company + branch, else 404. */
    protected function ensureInBranch(Request $request, object $model): void
    {
        abort_unless(
            (int) $model->company_id === $this->companyId($request)
                && (int) $model->store_id === $this->storeId($request),
            404
        );
    }
}
