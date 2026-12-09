<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Service;
use App\Services\AgentCrudService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ServiceController extends ApiController
{
    public function __construct(private readonly AgentCrudService $crudService) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->only(['status', 'q', 'per_page']);
        $paginator = $this->crudService->listServices($filters);

        $items = collect($paginator->items())
            ->map(fn (Service $service): array => $this->crudService->formatService($service))
            ->values()
            ->all();

        return $this->paginatedResponse(
            paginator: $paginator,
            items: $items,
            message: 'Services retrieved successfully.',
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
        $service = $this->crudService->getServiceDetail($identifier);
        $formatted = $this->crudService->formatService($service);
        $formatted['status_history'] = $service->statusHistory->map(fn ($entry): array => [
            'from_status' => $entry->from_status,
            'to_status' => $entry->to_status,
            'notes' => $entry->notes,
            'created_at' => $entry->created_at?->toIso8601String(),
        ])->values()->all();

        return $this->successResponse(
            data: $formatted,
            message: 'Service detail retrieved successfully.',
        );
    }

    public function store(Request $request): JsonResponse
    {
        $service = $this->crudService->createService($request->all());

        return $this->successResponse(
            data: $this->crudService->formatService($service),
            message: 'Service created successfully.',
            status: 201,
        );
    }

    public function update(Request $request, string $identifier): JsonResponse
    {
        $service = $this->crudService->updateService($identifier, $request->all());

        return $this->successResponse(
            data: $this->crudService->formatService($service),
            message: 'Service updated successfully.',
        );
    }

    public function updateStatus(Request $request, string $identifier): JsonResponse
    {
        $service = $this->crudService->updateServiceStatus($identifier, $request->all());

        return $this->successResponse(
            data: $this->crudService->formatService($service),
            message: 'Service status updated successfully.',
        );
    }

    public function destroy(string $identifier): JsonResponse
    {
        $deleted = $this->crudService->deleteService($identifier);

        return $this->successResponse(
            data: $deleted,
            message: 'Service deleted successfully.',
        );
    }
}
