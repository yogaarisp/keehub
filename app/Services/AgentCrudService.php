<?php

namespace App\Services;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Inventory;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatusHistory;
use App\Models\Product;
use App\Models\Service;
use App\Models\ServiceStatusHistory;
use App\Models\StockMovement;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class AgentCrudService
{
    public function __construct(private readonly AgentApiService $agentApi) {}

    // =========================================================================
    // PRODUCTS & INVENTORY STOCK CRUD
    // =========================================================================

    /**
     * Create a new Product along with its initial Inventory record.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function createProduct(array $payload): array
    {
        $validated = Validator::make($payload, [
            'name' => ['required', 'string', 'max:255'],
            'sku' => ['nullable', 'string', 'max:100', 'unique:products,sku'],
            'category_id' => ['nullable', 'integer', 'exists:categories,id'],
            'category_name' => ['nullable', 'string', 'max:150'],
            'brand_id' => ['nullable', 'integer', 'exists:brands,id'],
            'brand_name' => ['nullable', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:5000'],
            'price' => ['required', 'integer', 'min:0'],
            'cost_price' => ['nullable', 'integer', 'min:0'],
            'warranty' => ['nullable', 'string', 'max:100'],
            'weight_grams' => ['nullable', 'numeric', 'min:0'],
            'dimensions' => ['nullable', 'string', 'max:100'],
            'is_active' => ['nullable', 'boolean'],
            'is_featured' => ['nullable', 'boolean'],
            'initial_stock' => ['nullable', 'integer', 'min:0'],
            'current_stock' => ['nullable', 'integer', 'min:0'],
            'min_stock' => ['nullable', 'integer', 'min:0'],
        ])->validate();

        $product = DB::transaction(function () use ($validated): Product {
            $categoryId = $this->resolveCategoryId(
                $validated['category_id'] ?? null,
                $validated['category_name'] ?? null
            );
            $brandId = $this->resolveBrandId(
                $validated['brand_id'] ?? null,
                $validated['brand_name'] ?? null
            );

            $sku = ! empty($validated['sku'])
                ? strtoupper(trim((string) $validated['sku']))
                : $this->generateUniqueSku($validated['name']);

            $slug = $this->generateUniqueProductSlug($validated['name']);
            $price = (int) $validated['price'];
            $costPrice = array_key_exists('cost_price', $validated) && $validated['cost_price'] !== null
                ? (int) $validated['cost_price']
                : $price;

            $product = Product::query()->create([
                'sku' => $sku,
                'name' => $validated['name'],
                'slug' => $slug,
                'category_id' => $categoryId,
                'brand_id' => $brandId,
                'description' => $validated['description'] ?? null,
                'price' => $price,
                'cost_price' => $costPrice,
                'warranty' => $validated['warranty'] ?? null,
                'weight_grams' => $validated['weight_grams'] ?? null,
                'dimensions' => $validated['dimensions'] ?? null,
                'is_active' => $validated['is_active'] ?? true,
                'is_featured' => $validated['is_featured'] ?? false,
            ]);

            $initialStock = (int) ($validated['initial_stock'] ?? $validated['current_stock'] ?? 0);
            $minStock = (int) ($validated['min_stock'] ?? 2);

            Inventory::query()->create([
                'product_id' => $product->id,
                'current_stock' => 0,
                'min_stock' => $minStock,
            ]);

            if ($initialStock > 0) {
                InventoryService::move($product, 'in', $initialStock, null, null, 'Initial stock via Keetech Agent');
            }

            return $product->fresh(['inventory', 'category', 'brand', 'specs']) ?? $product;
        });

        return $this->agentApi->formatProduct($product, includeSpecs: true);
    }

    /**
     * Update an existing Product and optionally its stock/min_stock.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function updateProduct(int|string $identifier, array $payload): array
    {
        $product = $this->findProductModel($identifier);

        $validated = Validator::make($payload, [
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'sku' => ['sometimes', 'required', 'string', 'max:100', Rule::unique('products', 'sku')->ignore($product->id)],
            'category_id' => ['sometimes', 'integer', 'exists:categories,id'],
            'category_name' => ['sometimes', 'nullable', 'string', 'max:150'],
            'brand_id' => ['sometimes', 'nullable', 'integer', 'exists:brands,id'],
            'brand_name' => ['sometimes', 'nullable', 'string', 'max:150'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'price' => ['sometimes', 'integer', 'min:0'],
            'cost_price' => ['sometimes', 'integer', 'min:0'],
            'warranty' => ['sometimes', 'nullable', 'string', 'max:100'],
            'weight_grams' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'dimensions' => ['sometimes', 'nullable', 'string', 'max:100'],
            'is_active' => ['sometimes', 'boolean'],
            'is_featured' => ['sometimes', 'boolean'],
            'current_stock' => ['sometimes', 'integer', 'min:0'],
            'min_stock' => ['sometimes', 'integer', 'min:0'],
        ])->validate();

        $updated = DB::transaction(function () use ($product, $validated): Product {
            $updates = collect($validated)->except(['category_name', 'brand_name', 'current_stock', 'min_stock'])->all();

            if (! empty($validated['category_name']) && ! isset($validated['category_id'])) {
                $updates['category_id'] = $this->resolveCategoryId(null, $validated['category_name']);
            }
            if (array_key_exists('brand_name', $validated) && ! isset($validated['brand_id'])) {
                $updates['brand_id'] = $this->resolveBrandId(null, $validated['brand_name']);
            }

            if ($updates !== []) {
                $product->update($updates);
            }

            $inventory = Inventory::query()->firstOrCreate(
                ['product_id' => $product->id],
                ['current_stock' => 0, 'min_stock' => 0]
            );

            if (array_key_exists('min_stock', $validated)) {
                $inventory->update(['min_stock' => (int) $validated['min_stock']]);
            }

            if (array_key_exists('current_stock', $validated)) {
                $targetStock = (int) $validated['current_stock'];
                $delta = $targetStock - (int) $inventory->current_stock;
                if ($delta !== 0) {
                    InventoryService::move($product, 'adjustment', $delta, null, null, 'Stock updated via Keetech Agent');
                }
            }

            return $product->fresh(['inventory', 'category', 'brand', 'specs']) ?? $product;
        });

        return $this->agentApi->formatProduct($updated, includeSpecs: true);
    }

    /**
     * Adjust or set stock for a Product (in, out, adjustment, or set).
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function updateProductStock(int|string $identifier, array $payload): array
    {
        $product = $this->findProductModel($identifier);

        $validated = Validator::make($payload, [
            'action' => ['nullable', 'string', Rule::in(['in', 'out', 'adjustment', 'set'])],
            'type' => ['nullable', 'string', Rule::in(['in', 'out', 'adjustment', 'set'])],
            'quantity' => ['required', 'integer'],
            'min_stock' => ['nullable', 'integer', 'min:0'],
            'notes' => ['nullable', 'string', 'max:500'],
        ])->validate();

        return DB::transaction(function () use ($product, $validated): array {
            $inventory = Inventory::query()->firstOrCreate(
                ['product_id' => $product->id],
                ['current_stock' => 0, 'min_stock' => 0]
            );

            if (array_key_exists('min_stock', $validated) && $validated['min_stock'] !== null) {
                $inventory->update(['min_stock' => (int) $validated['min_stock']]);
            }

            $mode = $validated['action'] ?? $validated['type'] ?? 'set';
            $qty = (int) $validated['quantity'];
            $notes = $validated['notes'] ?? 'Stock adjusted via Keetech Agent';

            $movement = null;
            if ($mode === 'set') {
                if ($qty < 0) {
                    throw new \DomainException('Stok tidak boleh negatif.');
                }
                $delta = $qty - (int) $inventory->current_stock;
                if ($delta !== 0) {
                    $movement = InventoryService::move($product, 'adjustment', $delta, null, null, $notes);
                }
            } else {
                $movement = InventoryService::move($product, $mode, $qty, null, null, $notes);
            }

            $freshProduct = $product->fresh(['inventory', 'category', 'brand']) ?? $product;

            return [
                'product' => $this->agentApi->formatProduct($freshProduct),
                'movement' => $movement ? [
                    'id' => $movement->id,
                    'type' => $movement->type,
                    'quantity' => $movement->quantity,
                    'stock_before' => $movement->stock_before,
                    'stock_after' => $movement->stock_after,
                    'notes' => $movement->notes,
                ] : null,
            ];
        });
    }

    /**
     * Delete a Product by ID or SKU.
     *
     * @return array<string, mixed>
     */
    public function deleteProduct(int|string $identifier): array
    {
        $product = $this->findProductModel($identifier);
        $summary = [
            'id' => $product->id,
            'sku' => $product->sku,
            'name' => $product->name,
        ];

        $product->delete();

        return $summary;
    }

    // =========================================================================
    // ORDERS UPDATE, STATUS, & DELETE
    // =========================================================================

    /**
     * Update an existing Order (header fields, items, and/or status).
     *
     * @param  array<string, mixed>  $payload
     */
    public function updateOrder(int|string $identifier, array $payload): Order
    {
        $order = $this->agentApi->getOrderDetail($identifier);

        $validated = Validator::make($payload, [
            'customer_id' => ['sometimes', 'nullable', 'integer', 'exists:customers,id'],
            'channel' => ['sometimes', 'string', Rule::in(Order::CHANNELS)],
            'type' => ['sometimes', 'string', Rule::in(Order::TYPES)],
            'status' => ['sometimes', 'string'],
            'discount' => ['sometimes', 'integer', 'min:0'],
            'shipping_cost' => ['sometimes', 'integer', 'min:0'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'shipping_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'shipping_phone' => ['sometimes', 'nullable', 'string', 'max:25'],
            'shipping_address' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'items' => ['sometimes', 'array', 'min:1'],
            'items.*.product_id' => ['nullable', 'integer', 'exists:products,id'],
            'items.*.item_type' => ['nullable', 'string', Rule::in(OrderItem::TYPES)],
            'items.*.name' => ['required_without:items.*.product_id', 'nullable', 'string', 'max:255'],
            'items.*.description' => ['nullable', 'string', 'max:1000'],
            'items.*.quantity' => ['required_with:items', 'integer', 'min:1'],
            'items.*.price' => ['required_without:items.*.product_id', 'nullable', 'integer', 'min:0'],
        ])->validate();

        return DB::transaction(function () use ($order, $validated): Order {
            $headerUpdates = collect($validated)->except(['items', 'status'])->all();
            if ($headerUpdates !== []) {
                $order->update($headerUpdates);
            }

            if (array_key_exists('items', $validated)) {
                $order->items()->delete();
                $invoice = $order->invoice()->first();
                $invoice?->items()->delete();

                foreach ($validated['items'] as $rawItem) {
                    $product = ! empty($rawItem['product_id'])
                        ? Product::query()->findOrFail((int) $rawItem['product_id'])
                        : null;
                    $qty = max(1, (int) ($rawItem['quantity'] ?? 1));
                    $price = (int) ($rawItem['price'] ?? $product?->price ?? 0);
                    $lineTotal = $qty * $price;
                    $name = $rawItem['name'] ?? $product?->name ?? 'Item';
                    $description = $rawItem['description'] ?? null;

                    $order->items()->create([
                        'item_type' => $rawItem['item_type'] ?? 'product',
                        'product_id' => $product?->id,
                        'name' => $name,
                        'description' => $description,
                        'quantity' => $qty,
                        'price' => $price,
                        'total' => $lineTotal,
                        'affects_stock' => ($rawItem['item_type'] ?? 'product') !== 'customer_owned',
                    ]);

                    $invoice?->items()->create([
                        'name' => $name,
                        'description' => $description,
                        'quantity' => $qty,
                        'price' => $price,
                        'total' => $lineTotal,
                    ]);
                }
            }

            $order->recalculateTotalsFromItems();

            if (! empty($validated['status'])) {
                $this->applyOrderStatusTransition($order, (string) $validated['status'], $validated['notes'] ?? null);
            }

            return $order->fresh(['customer', 'items.product:id,sku,name', 'invoice.items', 'statusHistory']) ?? $order;
        });
    }

    /**
     * Change an Order's status (handling natural aliases, stock deduction, and stock reversal).
     *
     * @param  array<string, mixed>  $payload
     */
    public function updateOrderStatus(int|string $identifier, array $payload): Order
    {
        $order = $this->agentApi->getOrderDetail($identifier);
        $rawStatus = (string) ($payload['status'] ?? '');
        $normalizedStatus = $this->normalizeOrderStatus($rawStatus);

        $validated = Validator::make([
            'status' => $normalizedStatus,
            'notes' => $payload['notes'] ?? null,
        ], [
            'status' => ['required', 'string', Rule::in(Order::STATUSES)],
            'notes' => ['nullable', 'string', 'max:1000'],
        ])->validate();

        return DB::transaction(function () use ($order, $validated): Order {
            $this->applyOrderStatusTransition($order, $validated['status'], $validated['notes'] ?? null);

            return $order->fresh(['customer', 'items.product:id,sku,name', 'invoice.items', 'statusHistory']) ?? $order;
        });
    }

    /**
     * Delete an Order (reversing any deducted stock first).
     *
     * @return array<string, mixed>
     */
    public function deleteOrder(int|string $identifier): array
    {
        $order = $this->agentApi->getOrderDetail($identifier);

        return DB::transaction(function () use ($order): array {
            InventoryService::reverseMovementsFor(
                Order::class,
                $order->id,
                null,
                "Stock reversal: order {$order->code} deleted via Keetech Agent"
            );

            $summary = [
                'id' => $order->id,
                'code' => $order->code,
                'status' => $order->status,
            ];

            $order->delete();

            return $summary;
        });
    }

    // =========================================================================
    // IT SERVICES (/admin/services) FULL CRUD & STATUS
    // =========================================================================

    /**
     * List IT Services (/admin/services) with optional filters.
     *
     * @param  array<string, mixed>  $filters
     */
    public function listServices(array $filters = []): LengthAwarePaginator
    {
        $query = Service::query()->with(['customer', 'items', 'technician:id,name']);

        $status = trim((string) ($filters['status'] ?? ''));
        if ($status !== '') {
            $query->where('status', $this->normalizeServiceStatus($status));
        }

        $search = trim((string) ($filters['q'] ?? ''));
        if ($search !== '') {
            $like = '%'.$this->escapeLike($search).'%';
            $query->where(function ($sub) use ($like): void {
                $sub->where('code', 'like', $like)
                    ->orWhere('invoice_number', 'like', $like)
                    ->orWhere('device_name', 'like', $like)
                    ->orWhere('company_name', 'like', $like)
                    ->orWhere('problem_description', 'like', $like)
                    ->orWhereHas('customer', function ($cq) use ($like): void {
                        $cq->where('name', 'like', $like)
                            ->orWhere('whatsapp', 'like', $like);
                    });
            });
        }

        $perPage = min(100, max(1, (int) ($filters['per_page'] ?? 20)));

        return $query->latest('id')->paginate($perPage);
    }

    /**
     * Find a Service by ID, SVC-... code, or INV-SVC-... invoice_number.
     */
    public function getServiceDetail(int|string $identifier): Service
    {
        $relations = ['customer', 'items', 'technician:id,name', 'statusHistory'];

        if (is_int($identifier) || ctype_digit((string) $identifier)) {
            $service = Service::query()->with($relations)->find((int) $identifier);
            if ($service) {
                return $service;
            }
        }

        return Service::query()
            ->with($relations)
            ->where('code', (string) $identifier)
            ->orWhere('invoice_number', (string) $identifier)
            ->firstOrFail();
    }

    /**
     * Create a new IT Service ticket (/admin/services).
     *
     * @param  array<string, mixed>  $payload
     */
    public function createService(array $payload): Service
    {
        $validated = Validator::make($payload, [
            'customer_id' => ['nullable', 'integer', 'exists:customers,id'],
            'customer_name' => ['nullable', 'string', 'max:255'],
            'customer_whatsapp' => ['nullable', 'string', 'max:25'],
            'company_name' => ['nullable', 'string', 'max:255'],
            'source' => ['nullable', 'string', Rule::in(['website', 'walk_in', 'whatsapp', 'admin'])],
            'service_type' => ['nullable', 'string', 'max:50'],
            'device_name' => ['required', 'string', 'max:255'],
            'serial_number' => ['nullable', 'string', 'max:100'],
            'device_specs' => ['nullable', 'string', 'max:500'],
            'completeness' => ['nullable', 'string', 'max:500'],
            'problem_description' => ['nullable', 'string', 'max:3000'],
            'diagnosis' => ['nullable', 'string', 'max:3000'],
            'estimated_cost' => ['nullable', 'integer', 'min:0'],
            'status' => ['nullable', 'string', Rule::in(Service::STATUSES)],
            'due_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:3000'],
            'items' => ['nullable', 'array'],
            'items.*.item_type' => ['nullable', 'string', Rule::in(['product', 'labor', 'customer_owned'])],
            'items.*.part_source' => ['nullable', 'string', Rule::in(['keehub', 'vendor'])],
            'items.*.bill_to_client' => ['nullable', 'boolean'],
            'items.*.product_id' => ['nullable', 'integer', 'exists:products,id'],
            'items.*.name' => ['required_without:items.*.product_id', 'nullable', 'string', 'max:255'],
            'items.*.description' => ['nullable', 'string', 'max:1000'],
            'items.*.quantity' => ['nullable', 'integer', 'min:1'],
            'items.*.price' => ['nullable', 'integer', 'min:0'],
        ])->validate();

        return DB::transaction(function () use ($validated): Service {
            $customerId = $this->resolveOrCreateCustomer(
                $validated['customer_id'] ?? null,
                $validated['customer_name'] ?? null,
                $validated['customer_whatsapp'] ?? null
            );

            $status = $validated['status'] ?? 'received';

            $service = Service::query()->create([
                'code' => Service::generateCode(),
                'invoice_number' => Service::generateInvoiceNumber(),
                'customer_id' => $customerId,
                'company_name' => $validated['company_name'] ?? null,
                'source' => $validated['source'] ?? 'whatsapp',
                'service_type' => $validated['service_type'] ?? 'troubleshooting',
                'device_name' => $validated['device_name'],
                'serial_number' => $validated['serial_number'] ?? null,
                'device_specs' => $validated['device_specs'] ?? null,
                'completeness' => $validated['completeness'] ?? null,
                'problem_description' => $validated['problem_description'] ?? null,
                'diagnosis' => $validated['diagnosis'] ?? null,
                'estimated_cost' => (int) ($validated['estimated_cost'] ?? 0),
                'total_cost' => 0,
                'status' => $status,
                'due_date' => $validated['due_date'] ?? null,
                'completed_at' => $status === 'completed' ? now() : null,
                'notes' => $validated['notes'] ?? null,
            ]);

            if (! empty($validated['items'])) {
                $this->replaceServiceItems($service, $validated['items']);
            }

            ServiceStatusHistory::query()->create([
                'service_id' => $service->id,
                'from_status' => null,
                'to_status' => $service->status,
                'notes' => 'Service created via Keetech Agent',
            ]);

            return $service->fresh(['customer', 'items', 'technician:id,name', 'statusHistory']) ?? $service;
        });
    }

    /**
     * Update an IT Service ticket (header fields, items, and/or status).
     *
     * @param  array<string, mixed>  $payload
     */
    public function updateService(int|string $identifier, array $payload): Service
    {
        $service = $this->getServiceDetail($identifier);

        $validated = Validator::make($payload, [
            'customer_id' => ['sometimes', 'nullable', 'integer', 'exists:customers,id'],
            'company_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'service_type' => ['sometimes', 'string', 'max:50'],
            'device_name' => ['sometimes', 'string', 'max:255'],
            'serial_number' => ['sometimes', 'nullable', 'string', 'max:100'],
            'device_specs' => ['sometimes', 'nullable', 'string', 'max:500'],
            'completeness' => ['sometimes', 'nullable', 'string', 'max:500'],
            'problem_description' => ['sometimes', 'nullable', 'string', 'max:3000'],
            'diagnosis' => ['sometimes', 'nullable', 'string', 'max:3000'],
            'estimated_cost' => ['sometimes', 'integer', 'min:0'],
            'status' => ['sometimes', 'string'],
            'due_date' => ['sometimes', 'nullable', 'date'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:3000'],
            'items' => ['sometimes', 'array'],
            'items.*.item_type' => ['nullable', 'string', Rule::in(['product', 'labor', 'customer_owned'])],
            'items.*.part_source' => ['nullable', 'string', Rule::in(['keehub', 'vendor'])],
            'items.*.bill_to_client' => ['nullable', 'boolean'],
            'items.*.product_id' => ['nullable', 'integer', 'exists:products,id'],
            'items.*.name' => ['required_without:items.*.product_id', 'nullable', 'string', 'max:255'],
            'items.*.description' => ['nullable', 'string', 'max:1000'],
            'items.*.quantity' => ['nullable', 'integer', 'min:1'],
            'items.*.price' => ['nullable', 'integer', 'min:0'],
        ])->validate();

        return DB::transaction(function () use ($service, $validated): Service {
            $headerUpdates = collect($validated)->except(['items', 'status'])->all();
            if ($headerUpdates !== []) {
                $service->update($headerUpdates);
            }

            if (array_key_exists('items', $validated)) {
                $this->replaceServiceItems($service, $validated['items']);
            }

            if (! empty($validated['status'])) {
                $this->applyServiceStatus($service, (string) $validated['status'], $validated['notes'] ?? null);
            }

            return $service->fresh(['customer', 'items', 'technician:id,name', 'statusHistory']) ?? $service;
        });
    }

    /**
     * Change status of an IT Service ticket.
     *
     * @param  array<string, mixed>  $payload
     */
    public function updateServiceStatus(int|string $identifier, array $payload): Service
    {
        $service = $this->getServiceDetail($identifier);
        $normalized = $this->normalizeServiceStatus((string) ($payload['status'] ?? ''));

        $validated = Validator::make([
            'status' => $normalized,
            'notes' => $payload['notes'] ?? null,
        ], [
            'status' => ['required', 'string', Rule::in(Service::STATUSES)],
            'notes' => ['nullable', 'string', 'max:2000'],
        ])->validate();

        return DB::transaction(function () use ($service, $validated): Service {
            $this->applyServiceStatus($service, $validated['status'], $validated['notes'] ?? null);

            return $service->fresh(['customer', 'items', 'technician:id,name', 'statusHistory']) ?? $service;
        });
    }

    /**
     * Delete an IT Service ticket.
     *
     * @return array<string, mixed>
     */
    public function deleteService(int|string $identifier): array
    {
        $service = $this->getServiceDetail($identifier);
        $summary = [
            'id' => $service->id,
            'code' => $service->code,
            'invoice_number' => $service->invoice_number,
            'device_name' => $service->device_name,
        ];

        $service->delete();

        return $summary;
    }

    /**
     * Format a Service model for JSON serialization.
     *
     * @return array<string, mixed>
     */
    public function formatService(Service $service): array
    {
        return [
            'id' => $service->id,
            'code' => $service->code,
            'invoice_number' => $service->invoice_number,
            'source' => $service->source,
            'service_type' => $service->service_type,
            'device_name' => $service->device_name,
            'serial_number' => $service->serial_number,
            'device_specs' => $service->device_specs,
            'completeness' => $service->completeness,
            'problem_description' => $service->problem_description,
            'diagnosis' => $service->diagnosis,
            'status' => $service->status,
            'estimated_cost' => $service->estimated_cost,
            'total_cost' => $service->total_cost,
            'company_name' => $service->company_name,
            'due_date' => $service->due_date?->toDateString(),
            'completed_at' => $service->completed_at?->toIso8601String(),
            'notes' => $service->notes,
            'invoice_pdf_url' => route('service.public.invoice.pdf', $service),
            'customer' => $service->customer ? [
                'id' => $service->customer->id,
                'name' => $service->customer->name,
                'whatsapp' => $service->customer->whatsapp,
                'email' => $service->customer->email,
            ] : null,
            'items' => $service->relationLoaded('items')
                ? $service->items->map(fn ($item): array => [
                    'id' => $item->id,
                    'item_type' => $item->item_type,
                    'part_source' => $item->part_source,
                    'bill_to_client' => (bool) ($item->bill_to_client ?? true),
                    'product_id' => $item->product_id,
                    'name' => $item->name,
                    'description' => $item->description,
                    'quantity' => $item->quantity,
                    'price' => $item->price,
                    'total' => $item->total,
                ])->values()->all()
                : [],
            'created_at' => $service->created_at?->toIso8601String(),
            'updated_at' => $service->updated_at?->toIso8601String(),
        ];
    }

    // =========================================================================
    // CUSTOMERS (/admin/customers) FULL CRUD
    // =========================================================================

    /**
     * List Customers with optional search filter.
     *
     * @param  array<string, mixed>  $filters
     */
    public function listCustomers(array $filters = []): LengthAwarePaginator
    {
        $query = Customer::query()->withCount(['orders', 'services']);

        $search = trim((string) ($filters['q'] ?? ''));
        if ($search !== '') {
            $like = '%'.$this->escapeLike($search).'%';
            $query->where(function ($sub) use ($like): void {
                $sub->where('name', 'like', $like)
                    ->orWhere('whatsapp', 'like', $like)
                    ->orWhere('email', 'like', $like)
                    ->orWhere('notes', 'like', $like);
            });
        }

        $perPage = min(100, max(1, (int) ($filters['per_page'] ?? 20)));

        return $query->latest('id')->paginate($perPage);
    }

    /**
     * Get a Customer by ID.
     */
    public function getCustomerDetail(int|string $id): Customer
    {
        return Customer::query()
            ->withCount(['orders', 'services'])
            ->findOrFail((int) $id);
    }

    /**
     * Create a new Customer.
     *
     * @param  array<string, mixed>  $payload
     */
    public function createCustomer(array $payload): Customer
    {
        $validated = Validator::make($payload, [
            'name' => ['required', 'string', 'max:255'],
            'whatsapp' => ['nullable', 'string', 'max:25'],
            'email' => ['nullable', 'email', 'max:255'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ])->validate();

        return Customer::query()->create([
            'name' => $validated['name'],
            'whatsapp' => ! empty($validated['whatsapp']) ? $validated['whatsapp'] : '-',
            'email' => $validated['email'] ?? null,
            'notes' => $validated['notes'] ?? null,
        ]);
    }

    /**
     * Update an existing Customer.
     *
     * @param  array<string, mixed>  $payload
     */
    public function updateCustomer(int|string $id, array $payload): Customer
    {
        $customer = Customer::query()->findOrFail((int) $id);

        $validated = Validator::make($payload, [
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'whatsapp' => ['sometimes', 'required', 'string', 'max:25'],
            'email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ])->validate();

        $customer->update($validated);

        return $customer->fresh() ?? $customer;
    }

    /**
     * Delete a Customer.
     *
     * @return array<string, mixed>
     */
    public function deleteCustomer(int|string $id): array
    {
        $customer = Customer::query()->findOrFail((int) $id);
        $summary = [
            'id' => $customer->id,
            'name' => $customer->name,
            'whatsapp' => $customer->whatsapp,
        ];

        $customer->delete();

        return $summary;
    }

    /**
     * Format a Customer model for JSON serialization.
     *
     * @return array<string, mixed>
     */
    public function formatCustomer(Customer $customer): array
    {
        return [
            'id' => $customer->id,
            'name' => $customer->name,
            'whatsapp' => $customer->whatsapp,
            'email' => $customer->email,
            'notes' => $customer->notes,
            'orders_count' => $customer->orders_count ?? null,
            'services_count' => $customer->services_count ?? null,
            'created_at' => $customer->created_at?->toIso8601String(),
            'updated_at' => $customer->updated_at?->toIso8601String(),
        ];
    }

    // =========================================================================
    // INTERNAL HELPERS
    // =========================================================================

    private function findProductModel(int|string $identifier): Product
    {
        if (is_int($identifier) || ctype_digit((string) $identifier)) {
            $product = Product::query()->find((int) $identifier);
            if ($product) {
                return $product;
            }
        }

        return Product::query()
            ->where('sku', (string) $identifier)
            ->orWhere('slug', (string) $identifier)
            ->firstOrFail();
    }

    private function resolveCategoryId(?int $categoryId, ?string $categoryName): int
    {
        if ($categoryId) {
            return $categoryId;
        }

        if ($categoryName !== null && trim($categoryName) !== '') {
            $trimmed = trim($categoryName);
            $slug = Str::slug($trimmed);
            $existing = Category::query()
                ->where('slug', $slug)
                ->orWhere('name', $trimmed)
                ->first();

            if ($existing) {
                return $existing->id;
            }

            return Category::query()->create([
                'name' => $trimmed,
                'slug' => $slug.'-'.Str::lower(Str::random(4)),
                'is_active' => true,
            ])->id;
        }

        $first = Category::query()->first();
        if ($first) {
            return $first->id;
        }

        return Category::query()->create([
            'name' => 'Umum',
            'slug' => 'umum',
            'is_active' => true,
        ])->id;
    }

    private function resolveBrandId(?int $brandId, ?string $brandName): ?int
    {
        if ($brandId) {
            return $brandId;
        }

        if ($brandName === null || trim($brandName) === '') {
            return null;
        }

        $trimmed = trim($brandName);
        $slug = Str::slug($trimmed);
        $existing = Brand::query()
            ->where('slug', $slug)
            ->orWhere('name', $trimmed)
            ->first();

        if ($existing) {
            return $existing->id;
        }

        return Brand::query()->create([
            'name' => $trimmed,
            'slug' => $slug.'-'.Str::lower(Str::random(4)),
            'is_active' => true,
        ])->id;
    }

    private function generateUniqueSku(string $name): string
    {
        $prefix = strtoupper(Str::substr(preg_replace('/[^A-Za-z0-9]/', '', $name) ?: 'PRD', 0, 4));

        do {
            $candidate = 'SKU-'.$prefix.'-'.random_int(1000, 9999);
        } while (Product::query()->where('sku', $candidate)->exists());

        return $candidate;
    }

    private function generateUniqueProductSlug(string $name): string
    {
        $base = Str::slug($name) ?: 'produk';
        $slug = $base;
        $counter = 1;

        while (Product::query()->where('slug', $slug)->exists()) {
            $counter++;
            $slug = $base.'-'.$counter;
        }

        return $slug;
    }

    private function applyOrderStatusTransition(Order $order, string $rawTarget, ?string $notes = null): void
    {
        $target = $this->normalizeOrderStatus($rawTarget);
        if (! in_array($target, Order::STATUSES, true)) {
            throw new \DomainException("Status order tidak valid: {$rawTarget}");
        }

        if ($order->status === $target) {
            return;
        }

        if (OrderService::canTransition($order->status, $target)) {
            OrderService::setStatus($order, $target, $notes ?? 'Updated via Keetech Agent');

            return;
        }

        // Direct admin status jump via Agent (e.g., pending -> completed): preserve stock & history invariants
        $from = $order->status;
        $order->update(['status' => $target]);

        OrderStatusHistory::query()->create([
            'order_id' => $order->id,
            'from_status' => $from,
            'to_status' => $target,
            'notes' => $notes ?? 'Status updated directly via Keetech Agent',
        ]);

        if (in_array($target, ['confirmed', 'processing', 'ready', 'shipped', 'completed'], true)) {
            $alreadyOut = StockMovement::query()
                ->where('reference_type', Order::class)
                ->where('reference_id', $order->id)
                ->where('type', 'out')
                ->exists();

            if (! $alreadyOut) {
                $order->load('items.product');
                foreach ($order->items as $item) {
                    if ($item->item_type === 'customer_owned' || ! $item->affects_stock || ! $item->product) {
                        continue;
                    }
                    InventoryService::move(
                        $item->product,
                        'out',
                        $item->quantity,
                        Order::class,
                        $order->id,
                        "Order {$order->code}",
                    );
                }
            }
        } elseif ($target === 'cancelled') {
            InventoryService::reverseMovementsFor(
                Order::class,
                $order->id,
                null,
                "Reversal: order {$order->code} cancelled via Keetech Agent"
            );
        }
    }

    private function applyServiceStatus(Service $service, string $rawStatus, ?string $notes = null): void
    {
        $target = $this->normalizeServiceStatus($rawStatus);
        if (! in_array($target, Service::STATUSES, true)) {
            throw new \DomainException("Status servis tidak valid: {$rawStatus}");
        }

        if ($service->status === $target) {
            return;
        }

        $from = $service->status;
        $updates = ['status' => $target];
        if ($target === 'completed' && ! $service->completed_at) {
            $updates['completed_at'] = now();
        }
        $service->update($updates);

        ServiceStatusHistory::query()->create([
            'service_id' => $service->id,
            'from_status' => $from,
            'to_status' => $target,
            'notes' => $notes ?? 'Updated via Keetech Agent',
        ]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $rawItems
     */
    private function replaceServiceItems(Service $service, array $rawItems): void
    {
        $service->items()->delete();

        foreach ($rawItems as $rawItem) {
            $product = ! empty($rawItem['product_id'])
                ? Product::query()->findOrFail((int) $rawItem['product_id'])
                : null;
            $qty = max(1, (int) ($rawItem['quantity'] ?? 1));
            $price = (int) ($rawItem['price'] ?? $product?->price ?? 0);
            $partSource = $rawItem['part_source'] ?? 'keehub';
            $billToClient = array_key_exists('bill_to_client', $rawItem)
                ? (bool) $rawItem['bill_to_client']
                : ($partSource !== 'vendor');

            $service->items()->create([
                'item_type' => $rawItem['item_type'] ?? ($product ? 'product' : 'labor'),
                'part_source' => $partSource,
                'bill_to_client' => $billToClient,
                'product_id' => $product?->id,
                'name' => $rawItem['name'] ?? $product?->name ?? 'Jasa Servis',
                'description' => $rawItem['description'] ?? null,
                'quantity' => $qty,
                'price' => $price,
                'total' => $qty * $price,
            ]);
        }

        $service->load('items');
        $service->syncTotalCost();
    }

    private function resolveOrCreateCustomer(?int $customerId, ?string $name, ?string $whatsapp): ?int
    {
        if ($customerId) {
            return $customerId;
        }

        $trimmedName = trim((string) $name);
        $trimmedWa = trim((string) $whatsapp);

        if ($trimmedName === '' && $trimmedWa === '') {
            return null;
        }

        if ($trimmedWa !== '' && $trimmedWa !== '-') {
            $existing = Customer::query()->where('whatsapp', $trimmedWa)->first();
            if ($existing) {
                return $existing->id;
            }
        }

        return Customer::query()->create([
            'name' => $trimmedName !== '' ? $trimmedName : 'Pelanggan Servis',
            'whatsapp' => $trimmedWa !== '' ? $trimmedWa : '-',
        ])->id;
    }

    private function normalizeOrderStatus(string $status): string
    {
        $clean = strtolower(trim($status));

        return match ($clean) {
            'menunggu', 'baru' => 'pending',
            'dikonfirmasi', 'konfirmasi' => 'confirmed',
            'diproses', 'proses' => 'processing',
            'siap', 'siap diambil' => 'ready',
            'dikirim', 'kirim' => 'shipped',
            'selesai', 'lunas', 'done' => 'completed',
            'batal', 'dibatalkan', 'cancel' => 'cancelled',
            default => $clean,
        };
    }

    private function normalizeServiceStatus(string $status): string
    {
        $clean = strtolower(trim($status));

        return match ($clean) {
            'diterima', 'masuk' => 'received',
            'dicek', 'pengecekan' => 'checking',
            'menunggu persetujuan', 'approval' => 'waiting_approval',
            'diproses', 'dikerjakan', 'proses' => 'processing',
            'dites', 'qc' => 'testing',
            'siap', 'siap diambil' => 'ready',
            'selesai', 'lunas', 'paid', 'done' => 'completed',
            'batal', 'dibatalkan', 'cancel' => 'cancelled',
            default => $clean,
        };
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }
}
