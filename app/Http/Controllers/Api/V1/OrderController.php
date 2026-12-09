<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Order;
use App\Services\AgentApiService;
use App\Services\AgentCrudService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OrderController extends ApiController
{
    public function __construct(
        private readonly AgentApiService $agentApi,
        private readonly AgentCrudService $crudService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->only(['status', 'q', 'per_page']);
        $paginator = $this->agentApi->listOrders($filters);

        $items = collect($paginator->items())
            ->map(fn (Order $order): array => $this->agentApi->formatOrder($order))
            ->values()
            ->all();

        return $this->paginatedResponse(
            paginator: $paginator,
            items: $items,
            message: 'Orders retrieved successfully.',
            extraMeta: [
                'filters' => [
                    'status' => $request->query('status'),
                    'q' => $request->query('q'),
                ],
            ],
        );
    }

    public function show(string $identifier): JsonResponse
    {
        $order = $this->agentApi->getOrderDetail($identifier);
        $formatted = $this->agentApi->formatOrder($order);
        $formatted['status_history'] = $order->statusHistory->map(fn ($entry): array => [
            'from_status' => $entry->from_status,
            'to_status' => $entry->to_status,
            'notes' => $entry->notes,
            'created_at' => $entry->created_at?->toIso8601String(),
        ])->values()->all();

        return $this->successResponse(
            data: $formatted,
            message: 'Order detail retrieved successfully.',
        );
    }

    public function store(Request $request): JsonResponse
    {
        $order = $this->agentApi->createOrder($request->all());

        return $this->successResponse(
            data: $this->agentApi->formatOrder($order),
            message: 'Order created successfully.',
            status: 201,
        );
    }

    public function update(Request $request, string $identifier): JsonResponse
    {
        $order = $this->crudService->updateOrder($identifier, $request->all());

        return $this->successResponse(
            data: $this->agentApi->formatOrder($order),
            message: 'Order updated successfully.',
        );
    }

    public function updateStatus(Request $request, string $identifier): JsonResponse
    {
        $order = $this->crudService->updateOrderStatus($identifier, $request->all());

        return $this->successResponse(
            data: $this->agentApi->formatOrder($order),
            message: 'Order status updated successfully.',
        );
    }

    public function destroy(string $identifier): JsonResponse
    {
        $deleted = $this->crudService->deleteOrder($identifier);

        return $this->successResponse(
            data: $deleted,
            message: 'Order deleted successfully.',
        );
    }
}
