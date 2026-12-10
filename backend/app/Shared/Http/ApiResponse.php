<?php

namespace App\Shared\Http;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The one response shape every /api/v1 endpoint uses:
 *
 *   success: {"data": ..., "meta": {...}}
 *   error:   {"error": {"code": "...", "message": "...", "details": {...}}}
 *
 * Errors are produced by {@see ApiExceptionRenderer}, never by hand.
 */
final class ApiResponse
{
    /** Arabic stays readable in responses instead of \uXXXX escapes. */
    public const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    /** @param array<string, mixed> $meta */
    public static function ok(mixed $data, array $meta = [], int $status = 200): JsonResponse
    {
        if ($data instanceof JsonResource) {
            $data = $data->resolve(request());
        }

        return response()->json(
            $meta === [] ? ['data' => $data] : ['data' => $data, 'meta' => $meta],
            $status,
            [],
            self::JSON_FLAGS,
        );
    }

    public static function created(mixed $data): JsonResponse
    {
        return self::ok($data, status: 201);
    }

    /**
     * A page of results; [$resource] is the JsonResource class for each item.
     *
     * @param  class-string<JsonResource>  $resource
     */
    public static function paginated(LengthAwarePaginator $page, string $resource): JsonResponse
    {
        return self::ok($resource::collection($page->items())->resolve(request()), [
            'page' => $page->currentPage(),
            'per_page' => $page->perPage(),
            'total' => $page->total(),
            'last_page' => $page->lastPage(),
        ]);
    }

    public static function noContent(): JsonResponse
    {
        return response()->json(null, 204);
    }
}
