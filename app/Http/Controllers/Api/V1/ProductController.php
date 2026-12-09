<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Product;
use App\Services\AgentApiService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProductController extends ApiController
{
    public function __construct(private readonly AgentApiService $agentApi) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->only(['q', 'category', 'low_stock', 'include_inactive', 'per_page']);
        $paginator = $this->agentApi->searchProducts($filters);

        $items = collect($paginator->items())
            ->map(fn (Product $product): array => $this->agentApi->formatProduct($product))
            ->values()
            ->all();

        return $this->paginatedResponse(
            paginator: $paginator,
            items: $items,
            message: 'Products retrieved successfully.',
            extraMeta: [
                'filters' => [
                    'q' => $request->query('q'),
                    'category' => $request->query('category'),
                    'low_stock' => $request->boolean('low_stock'),
                ],
            ],
        );
    }

    public function show(string $id): JsonResponse
    {
        $detail = $this->agentApi->getProductDetail($id);

        return $this->successResponse(
            data: $detail,
            message: 'Product detail retrieved successfully.',
        );
    }
}
