<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;

abstract class ApiController extends Controller
{
    /**
     * Return a standardized JSON response envelope.
     *
     * @param  array<string, mixed>  $meta
     */
    protected function successResponse(
        mixed $data,
        string $message = 'OK',
        int $status = 200,
        array $meta = []
    ): JsonResponse {
        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => $data,
            'meta' => $meta === [] ? (object) [] : $meta,
        ], $status);
    }

    /**
     * Return a standardized paginated JSON response envelope.
     *
     * @param  array<int, mixed>  $items
     * @param  array<string, mixed>  $extraMeta
     */
    protected function paginatedResponse(
        LengthAwarePaginator $paginator,
        array $items,
        string $message = 'OK',
        array $extraMeta = []
    ): JsonResponse {
        return $this->successResponse(
            data: $items,
            message: $message,
            status: 200,
            meta: array_merge([
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ], $extraMeta),
        );
    }
}
