<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Customer;
use App\Services\AgentCrudService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CustomerController extends ApiController
{
    public function __construct(private readonly AgentCrudService $crudService) {}

    public function index(Request $request): JsonResponse
    {
        $paginator = $this->crudService->listCustomers($request->only(['q', 'per_page']));

        $items = collect($paginator->items())
            ->map(fn (Customer $customer): array => $this->crudService->formatCustomer($customer))
            ->values()
            ->all();

        return $this->paginatedResponse(
            paginator: $paginator,
            items: $items,
            message: 'Customers retrieved successfully.',
            extraMeta: [
                'filters' => [
                    'q' => $request->query('q'),
                ],
            ],
        );
    }

    public function show(string $id): JsonResponse
    {
        $customer = $this->crudService->getCustomerDetail($id);

        return $this->successResponse(
            data: $this->crudService->formatCustomer($customer),
            message: 'Customer detail retrieved successfully.',
        );
    }

    public function store(Request $request): JsonResponse
    {
        $customer = $this->crudService->createCustomer($request->all());

        return $this->successResponse(
            data: $this->crudService->formatCustomer($customer),
            message: 'Customer created successfully.',
            status: 201,
        );
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $customer = $this->crudService->updateCustomer($id, $request->all());

        return $this->successResponse(
            data: $this->crudService->formatCustomer($customer),
            message: 'Customer updated successfully.',
        );
    }

    public function destroy(string $id): JsonResponse
    {
        $deleted = $this->crudService->deleteCustomer($id);

        return $this->successResponse(
            data: $deleted,
            message: 'Customer deleted successfully.',
        );
    }
}
