<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Inventory;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatusHistory;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\StockMovement;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class AgentApiService
{
    /**
     * Search products with stock and category information.
     *
     * @param  array<string, mixed>  $filters
     */
    public function searchProducts(array $filters = []): LengthAwarePaginator
    {
        $query = Product::query()->with(['inventory', 'category', 'brand']);

        if (! filter_var($filters['include_inactive'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $query->active();
        }

        $search = trim((string) ($filters['q'] ?? ''));
        if ($search !== '') {
            $like = '%'.$this->escapeLike($search).'%';
            $query->where(function ($subQuery) use ($like): void {
                $subQuery->where('name', 'like', $like)
                    ->orWhere('sku', 'like', $like)
                    ->orWhere('variant_label', 'like', $like)
                    ->orWhere('keywords', 'like', $like);
            });
        }

        $category = trim((string) ($filters['category'] ?? ''));
        if ($category !== '') {
            if (ctype_digit($category)) {
                $query->where('category_id', (int) $category);
            } else {
                $categoryLike = '%'.$this->escapeLike($category).'%';
                $query->whereHas('category', function ($categoryQuery) use ($category, $categoryLike): void {
                    $categoryQuery->where('slug', $category)
                        ->orWhere('name', 'like', $categoryLike);
                });
            }
        }

        if ($this->isTruthy($filters['low_stock'] ?? false)) {
            $query->where(function ($stockQuery): void {
                $stockQuery->whereDoesntHave('inventory')
                    ->orWhereHas('inventory', function ($inventoryQuery): void {
                        $inventoryQuery->whereColumn('current_stock', '<=', 'min_stock');
                    });
            });
        }

        $perPage = $this->normalizePerPage($filters['per_page'] ?? 20);

        return $query->orderBy('name')->paginate($perPage);
    }

    /**
     * Get low-stock or out-of-stock active products.
     *
     * @return Collection<int, Product>
     */
    public function getLowStockProducts(int $limit = 50): Collection
    {
        $limit = min(100, max(1, $limit));

        return Product::query()
            ->active()
            ->with(['inventory', 'category', 'brand'])
            ->where(function ($stockQuery): void {
                $stockQuery->whereDoesntHave('inventory')
                    ->orWhereHas('inventory', function ($inventoryQuery): void {
                        $inventoryQuery->whereColumn('current_stock', '<=', 'min_stock');
                    });
            })
            ->orderBy('name')
            ->limit($limit)
            ->get();
    }

    /**
     * Find a product by ID or SKU along with recent stock movements.
     *
     * @return array<string, mixed>
     */
    public function getProductDetail(int|string $identifier, int $movementLimit = 20): array
    {
        $query = Product::query()->with(['inventory', 'category', 'brand', 'specs']);

        $product = is_int($identifier) || ctype_digit((string) $identifier)
            ? $query->find((int) $identifier)
            : null;

        if (! $product) {
            $product = Product::query()
                ->with(['inventory', 'category', 'brand', 'specs'])
                ->where('sku', (string) $identifier)
                ->firstOrFail();
        }

        $movements = StockMovement::query()
            ->with('user:id,name')
            ->where('product_id', $product->id)
            ->latest('id')
            ->limit(min(100, max(1, $movementLimit)))
            ->get();

        $formatted = $this->formatProduct($product, includeSpecs: true);
        $formatted['recent_stock_movements'] = $movements->map(fn (StockMovement $movement): array => [
            'id' => $movement->id,
            'type' => $movement->type,
            'quantity' => $movement->quantity,
            'stock_before' => $movement->stock_before,
            'stock_after' => $movement->stock_after,
            'reference_type' => $movement->reference_type ? class_basename($movement->reference_type) : null,
            'reference_id' => $movement->reference_id,
            'notes' => $movement->notes,
            'user' => $movement->user ? [
                'id' => $movement->user->id,
                'name' => $movement->user->name,
            ] : null,
            'created_at' => $movement->created_at?->toIso8601String(),
        ])->values()->all();

        return $formatted;
    }

    /**
     * List orders with optional status and search filters.
     *
     * @param  array<string, mixed>  $filters
     */
    public function listOrders(array $filters = []): LengthAwarePaginator
    {
        $query = Order::query()->with(['customer', 'items.product:id,sku,name', 'invoice']);

        $status = trim((string) ($filters['status'] ?? ''));
        if ($status !== '') {
            $query->where('status', $status);
        }

        $search = trim((string) ($filters['q'] ?? ''));
        if ($search !== '') {
            $like = '%'.$this->escapeLike($search).'%';
            $query->where(function ($subQuery) use ($like): void {
                $subQuery->where('code', 'like', $like)
                    ->orWhere('shipping_name', 'like', $like)
                    ->orWhere('shipping_phone', 'like', $like)
                    ->orWhere('notes', 'like', $like)
                    ->orWhereHas('customer', function ($customerQuery) use ($like): void {
                        $customerQuery->where('name', 'like', $like)
                            ->orWhere('whatsapp', 'like', $like)
                            ->orWhere('email', 'like', $like);
                    });
            });
        }

        $perPage = $this->normalizePerPage($filters['per_page'] ?? 20);

        return $query->latest('id')->paginate($perPage);
    }

    /**
     * Find a single order by numeric ID or order code.
     */
    public function getOrderDetail(int|string $identifier): Order
    {
        $relations = ['customer', 'items.product:id,sku,name', 'invoice.items', 'statusHistory'];

        if (is_int($identifier) || ctype_digit((string) $identifier)) {
            $order = Order::query()->with($relations)->find((int) $identifier);
            if ($order) {
                return $order;
            }
        }

        return Order::query()
            ->with($relations)
            ->where('code', (string) $identifier)
            ->firstOrFail();
    }

    /**
     * Validate stock and create a new order.
     *
     * @param  array<string, mixed>  $payload
     */
    public function createOrder(array $payload): Order
    {
        $validated = Validator::make($payload, [
            'customer_id' => ['nullable', 'integer', 'exists:customers,id'],
            'customer' => ['nullable', 'array'],
            'customer.name' => ['required_with:customer', 'string', 'max:255'],
            'customer.whatsapp' => ['nullable', 'string', 'max:25'],
            'customer.email' => ['nullable', 'email', 'max:255'],
            'customer_name' => ['nullable', 'string', 'max:255'],
            'customer_whatsapp' => ['nullable', 'string', 'max:25'],
            'customer_email' => ['nullable', 'email', 'max:255'],
            'type' => ['nullable', 'string', Rule::in(Order::TYPES)],
            'channel' => ['nullable', 'string', Rule::in(Order::CHANNELS)],
            'discount' => ['nullable', 'integer', 'min:0'],
            'shipping_cost' => ['nullable', 'integer', 'min:0'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'shipping_name' => ['nullable', 'string', 'max:255'],
            'shipping_phone' => ['nullable', 'string', 'max:25'],
            'shipping_address' => ['nullable', 'string', 'max:1000'],
            'confirm' => ['nullable', 'boolean'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['nullable', 'integer', 'exists:products,id'],
            'items.*.item_type' => ['nullable', 'string', Rule::in(OrderItem::TYPES)],
            'items.*.name' => ['required_without:items.*.product_id', 'nullable', 'string', 'max:255'],
            'items.*.description' => ['nullable', 'string', 'max:1000'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.price' => ['required_without:items.*.product_id', 'nullable', 'integer', 'min:0'],
        ])->validate();

        return DB::transaction(function () use ($validated): Order {
            $this->assertSufficientStockForItems($validated['items']);

            $customerId = $this->resolveCustomerId($validated);

            $order = OrderService::createManual([
                'customer_id' => $customerId,
                'type' => $validated['type'] ?? 'product',
                'channel' => $validated['channel'] ?? 'whatsapp',
                'discount' => $validated['discount'] ?? 0,
                'shipping_cost' => $validated['shipping_cost'] ?? 0,
                'notes' => $validated['notes'] ?? null,
                'shipping_name' => $validated['shipping_name'] ?? null,
                'shipping_phone' => $validated['shipping_phone'] ?? null,
                'shipping_address' => $validated['shipping_address'] ?? null,
            ], $validated['items']);

            $this->syncItemDescriptions($order, $validated['items']);

            OrderStatusHistory::createInitial($order);

            if (! empty($validated['confirm'])) {
                OrderService::setStatus($order, 'confirmed', 'Confirmed via Agent API');
            }

            return $order->fresh(['customer', 'items.product:id,sku,name', 'invoice.items']) ?? $order;
        });
    }

    /**
     * List invoices with optional status and search filters.
     *
     * @param  array<string, mixed>  $filters
     */
    public function listInvoices(array $filters = []): LengthAwarePaginator
    {
        $query = Invoice::query()->with(['customer', 'order:id,code,status,channel', 'items', 'payments']);

        $status = trim((string) ($filters['status'] ?? ''));
        if ($status !== '') {
            $query->where('status', $status);
        }

        $search = trim((string) ($filters['q'] ?? ''));
        if ($search !== '') {
            $like = '%'.$this->escapeLike($search).'%';
            $query->where(function ($subQuery) use ($like): void {
                $subQuery->where('code', 'like', $like)
                    ->orWhere('notes', 'like', $like)
                    ->orWhereHas('order', function ($orderQuery) use ($like): void {
                        $orderQuery->where('code', 'like', $like);
                    })
                    ->orWhereHas('customer', function ($customerQuery) use ($like): void {
                        $customerQuery->where('name', 'like', $like)
                            ->orWhere('whatsapp', 'like', $like)
                            ->orWhere('email', 'like', $like);
                    });
            });
        }

        $perPage = $this->normalizePerPage($filters['per_page'] ?? 20);

        return $query->latest('id')->paginate($perPage);
    }

    /**
     * Find a single invoice by numeric ID or invoice code.
     */
    public function getInvoiceDetail(int|string $identifier): Invoice
    {
        $relations = ['customer', 'order:id,code,status,channel,shipping_address', 'items', 'payments'];

        if (is_int($identifier) || ctype_digit((string) $identifier)) {
            $invoice = Invoice::query()->with($relations)->find((int) $identifier);
            if ($invoice) {
                return $invoice;
            }
        }

        return Invoice::query()
            ->with($relations)
            ->where('code', (string) $identifier)
            ->firstOrFail();
    }

    /**
     * Create an invoice from order_id, quotation_id, or customer + items, and deduct stock when applicable.
     *
     * @param  array<string, mixed>  $payload
     */
    public function createInvoice(array $payload): Invoice
    {
        $validated = Validator::make($payload, [
            'order_id' => ['nullable', 'integer', 'exists:orders,id'],
            'quotation_id' => ['nullable', 'integer', 'exists:quotations,id'],
            'customer_id' => ['nullable', 'integer', 'exists:customers,id'],
            'customer' => ['nullable', 'array'],
            'customer.name' => ['required_with:customer', 'string', 'max:255'],
            'customer.whatsapp' => ['nullable', 'string', 'max:25'],
            'customer.email' => ['nullable', 'email', 'max:255'],
            'customer_name' => ['nullable', 'string', 'max:255'],
            'customer_whatsapp' => ['nullable', 'string', 'max:25'],
            'customer_email' => ['nullable', 'email', 'max:255'],
            'channel' => ['nullable', 'string', Rule::in(Order::CHANNELS)],
            'type' => ['nullable', 'string', Rule::in(Order::TYPES)],
            'discount' => ['nullable', 'integer', 'min:0'],
            'shipping' => ['nullable', 'integer', 'min:0'],
            'shipping_cost' => ['nullable', 'integer', 'min:0'],
            'due_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'deduct_stock' => ['nullable', 'boolean'],
            'items' => ['required_without_all:order_id,quotation_id', 'nullable', 'array', 'min:1'],
            'items.*.product_id' => ['nullable', 'integer', 'exists:products,id'],
            'items.*.item_type' => ['nullable', 'string', Rule::in(OrderItem::TYPES)],
            'items.*.name' => ['required_without:items.*.product_id', 'nullable', 'string', 'max:255'],
            'items.*.description' => ['nullable', 'string', 'max:1000'],
            'items.*.quantity' => ['required_with:items', 'integer', 'min:1'],
            'items.*.price' => ['required_without:items.*.product_id', 'nullable', 'integer', 'min:0'],
        ])->validate();

        return DB::transaction(function () use ($validated): Invoice {
            $deductStock = array_key_exists('deduct_stock', $validated)
                ? (bool) $validated['deduct_stock']
                : true;

            if (! empty($validated['order_id'])) {
                $order = Order::query()
                    ->with(['items.product', 'customer', 'invoice'])
                    ->lockForUpdate()
                    ->findOrFail((int) $validated['order_id']);

                if ($deductStock && $order->status === 'pending') {
                    $this->assertSufficientStockForOrder($order);
                    OrderService::setStatus($order, 'confirmed', 'Confirmed via Agent API invoice creation');
                }

                $invoice = OrderService::createInvoice($order);
            } elseif (! empty($validated['quotation_id'])) {
                $quotation = Quotation::query()
                    ->with('items')
                    ->lockForUpdate()
                    ->findOrFail((int) $validated['quotation_id']);

                if ($quotation->order_id) {
                    $order = Order::query()->with(['items.product', 'invoice'])->findOrFail($quotation->order_id);
                } else {
                    if ($quotation->status !== 'accepted') {
                        $quotation->update(['status' => 'accepted']);
                    }
                    $order = QuotationService::convertToOrder($quotation);
                    OrderStatusHistory::createInitial($order);
                }

                if ($deductStock && $order->status === 'pending') {
                    $this->assertSufficientStockForOrder($order);
                    OrderService::setStatus($order, 'confirmed', 'Confirmed from quotation via Agent API');
                }

                $invoice = OrderService::createInvoice($order);
            } else {
                $items = $validated['items'] ?? [];
                $this->assertSufficientStockForItems($items);

                $customerId = $this->resolveCustomerId($validated);
                $shippingCost = (int) ($validated['shipping'] ?? $validated['shipping_cost'] ?? 0);

                $order = OrderService::createManual([
                    'customer_id' => $customerId,
                    'type' => $validated['type'] ?? 'product',
                    'channel' => $validated['channel'] ?? 'whatsapp',
                    'discount' => (int) ($validated['discount'] ?? 0),
                    'shipping_cost' => $shippingCost,
                    'notes' => $validated['notes'] ?? null,
                ], $items);

                $this->syncItemDescriptions($order, $items);

                OrderStatusHistory::createInitial($order);

                if ($deductStock) {
                    OrderService::setStatus($order, 'confirmed', 'Auto-confirmed on Agent API invoice creation');
                }

                $invoice = OrderService::createInvoice($order);
            }

            $invoiceUpdates = [];
            if (array_key_exists('due_date', $validated)) {
                $invoiceUpdates['due_date'] = $validated['due_date'];
            }
            if (array_key_exists('notes', $validated)) {
                $invoiceUpdates['notes'] = $validated['notes'];
            }

            if ($invoiceUpdates !== []) {
                $invoice->update($invoiceUpdates);
            }

            return $invoice->fresh(['customer', 'order:id,code,status,channel,shipping_address', 'items', 'payments']) ?? $invoice;
        });
    }

    /**
     * List quotations with optional status and search filters.
     *
     * @param  array<string, mixed>  $filters
     */
    public function listQuotations(array $filters = []): LengthAwarePaginator
    {
        $query = Quotation::query()->with(['customer', 'items', 'order:id,code,status']);

        $status = trim((string) ($filters['status'] ?? ''));
        if ($status !== '') {
            $query->where('status', $status);
        }

        $search = trim((string) ($filters['q'] ?? ''));
        if ($search !== '') {
            $like = '%'.$this->escapeLike($search).'%';
            $query->where(function ($subQuery) use ($like): void {
                $subQuery->where('code', 'like', $like)
                    ->orWhere('notes', 'like', $like)
                    ->orWhereHas('customer', function ($customerQuery) use ($like): void {
                        $customerQuery->where('name', 'like', $like)
                            ->orWhere('whatsapp', 'like', $like);
                    });
            });
        }

        $perPage = $this->normalizePerPage($filters['per_page'] ?? 20);

        return $query->latest('id')->paginate($perPage);
    }

    /**
     * Generate a temporary signed URL to download/stream an invoice PDF.
     */
    public function generateInvoicePdfUrl(Invoice $invoice, int $ttlMinutes = 60): string
    {
        return URL::temporarySignedRoute(
            'api.v1.invoices.pdf.stream',
            now()->addMinutes($ttlMinutes),
            ['invoice' => $invoice->id]
        );
    }

    /**
     * Format a Product model for JSON serialization.
     *
     * @return array<string, mixed>
     */
    public function formatProduct(Product $product, bool $includeSpecs = false): array
    {
        $currentStock = (int) ($product->inventory?->current_stock ?? 0);
        $minStock = (int) ($product->inventory?->min_stock ?? 0);

        $data = [
            'id' => $product->id,
            'sku' => $product->sku,
            'name' => $product->name,
            'slug' => $product->slug,
            'price' => $product->price,
            'cost_price' => $product->cost_price,
            'warranty' => $product->warranty,
            'is_active' => $product->is_active,
            'is_featured' => $product->is_featured,
            'variant_group' => $product->variant_group,
            'variant_label' => $product->variant_label,
            'category' => $product->category ? [
                'id' => $product->category->id,
                'name' => $product->category->name,
                'slug' => $product->category->slug,
            ] : null,
            'brand' => $product->brand ? [
                'id' => $product->brand->id,
                'name' => $product->brand->name,
                'slug' => $product->brand->slug,
            ] : null,
            'stock' => [
                'current_stock' => $currentStock,
                'min_stock' => $minStock,
                'status' => $product->stockStatus(),
                'is_low_stock' => $currentStock <= $minStock,
            ],
        ];

        if ($includeSpecs) {
            $data['description'] = $product->description;
            $data['weight_grams'] = $product->weight_grams;
            $data['dimensions'] = $product->dimensions;
            $data['specs'] = $product->relationLoaded('specs')
                ? $product->specs->map(fn ($spec): array => [
                    'key' => $spec->key,
                    'value' => $spec->value,
                    'unit' => $spec->unit,
                ])->values()->all()
                : [];
        }

        return $data;
    }

    /**
     * Format an Order model for JSON serialization.
     *
     * @return array<string, mixed>
     */
    public function formatOrder(Order $order): array
    {
        return [
            'id' => $order->id,
            'code' => $order->code,
            'type' => $order->type,
            'channel' => $order->channel,
            'status' => $order->status,
            'subtotal' => $order->subtotal,
            'discount' => $order->discount,
            'shipping_cost' => $order->shipping_cost,
            'total' => $order->total,
            'notes' => $order->notes,
            'shipping_name' => $order->shipping_name,
            'shipping_phone' => $order->shipping_phone,
            'shipping_address' => $order->shipping_address,
            'customer' => $order->customer ? [
                'id' => $order->customer->id,
                'name' => $order->customer->name,
                'whatsapp' => $order->customer->whatsapp,
                'email' => $order->customer->email,
            ] : null,
            'items' => $order->relationLoaded('items')
                ? $order->items->map(fn (OrderItem $item): array => [
                    'id' => $item->id,
                    'item_type' => $item->item_type,
                    'product_id' => $item->product_id,
                    'sku' => $item->product?->sku,
                    'name' => $item->name,
                    'description' => $item->description,
                    'quantity' => $item->quantity,
                    'price' => $item->price,
                    'total' => $item->total,
                    'affects_stock' => $item->affects_stock,
                ])->values()->all()
                : [],
            'invoice' => $order->relationLoaded('invoice') && $order->invoice ? [
                'id' => $order->invoice->id,
                'code' => $order->invoice->code,
                'status' => $order->invoice->status,
                'total' => $order->invoice->total,
                'paid_amount' => $order->invoice->paid_amount,
                'remaining_amount' => $order->invoice->remainingAmount(),
            ] : null,
            'created_at' => $order->created_at?->toIso8601String(),
            'updated_at' => $order->updated_at?->toIso8601String(),
        ];
    }

    /**
     * Format an Invoice model for JSON serialization.
     *
     * @return array<string, mixed>
     */
    public function formatInvoice(Invoice $invoice): array
    {
        return [
            'id' => $invoice->id,
            'code' => $invoice->code,
            'order_id' => $invoice->order_id,
            'status' => $invoice->status,
            'subtotal' => $invoice->subtotal,
            'discount' => $invoice->discount,
            'shipping' => $invoice->shipping,
            'total' => $invoice->total,
            'paid_amount' => $invoice->paid_amount,
            'remaining_amount' => $invoice->remainingAmount(),
            'due_date' => $invoice->due_date?->toDateString(),
            'notes' => $invoice->notes,
            'pdf_url' => $this->generateInvoicePdfUrl($invoice),
            'customer' => $invoice->customer ? [
                'id' => $invoice->customer->id,
                'name' => $invoice->customer->name,
                'whatsapp' => $invoice->customer->whatsapp,
                'email' => $invoice->customer->email,
            ] : null,
            'order' => $invoice->relationLoaded('order') && $invoice->order ? [
                'id' => $invoice->order->id,
                'code' => $invoice->order->code,
                'status' => $invoice->order->status,
                'channel' => $invoice->order->channel,
            ] : null,
            'items' => $invoice->relationLoaded('items')
                ? $invoice->items->map(fn ($item): array => [
                    'id' => $item->id,
                    'name' => $item->name,
                    'description' => $item->description,
                    'quantity' => $item->quantity,
                    'price' => $item->price,
                    'total' => $item->total,
                ])->values()->all()
                : [],
            'payments' => $invoice->relationLoaded('payments')
                ? $invoice->payments->map(fn ($payment): array => [
                    'id' => $payment->id,
                    'code' => $payment->code,
                    'method' => $payment->method,
                    'amount' => $payment->amount,
                    'paid_at' => $payment->paid_at?->toDateString(),
                    'reference' => $payment->reference,
                ])->values()->all()
                : [],
            'created_at' => $invoice->created_at?->toIso8601String(),
            'updated_at' => $invoice->updated_at?->toIso8601String(),
        ];
    }

    /**
     * Format a Quotation model for JSON serialization.
     *
     * @return array<string, mixed>
     */
    public function formatQuotation(Quotation $quotation): array
    {
        return [
            'id' => $quotation->id,
            'code' => $quotation->code,
            'status' => $quotation->status,
            'quotation_date' => $quotation->quotation_date?->toDateString(),
            'expired_date' => $quotation->expired_date?->toDateString(),
            'subtotal' => $quotation->subtotal,
            'discount' => $quotation->discount,
            'shipping' => $quotation->shipping,
            'total' => $quotation->total,
            'notes' => $quotation->notes,
            'customer' => $quotation->customer ? [
                'id' => $quotation->customer->id,
                'name' => $quotation->customer->name,
                'whatsapp' => $quotation->customer->whatsapp,
            ] : null,
            'order' => $quotation->relationLoaded('order') && $quotation->order ? [
                'id' => $quotation->order->id,
                'code' => $quotation->order->code,
                'status' => $quotation->order->status,
            ] : null,
            'items' => $quotation->relationLoaded('items')
                ? $quotation->items->map(fn ($item): array => [
                    'id' => $item->id,
                    'item_type' => $item->item_type,
                    'product_id' => $item->product_id,
                    'name' => $item->name,
                    'quantity' => $item->quantity,
                    'price' => $item->price,
                    'total' => $item->total,
                ])->values()->all()
                : [],
            'created_at' => $quotation->created_at?->toIso8601String(),
        ];
    }

    /**
     * Ensure sufficient stock exists for all stock-affecting product items.
     *
     * @param  array<int, array<string, mixed>>  $items
     */
    private function assertSufficientStockForItems(array $items): void
    {
        $requestedByProduct = [];

        foreach ($items as $item) {
            $itemType = (string) ($item['item_type'] ?? 'product');
            $productId = $item['product_id'] ?? null;

            if ($itemType === 'customer_owned' || empty($productId)) {
                continue;
            }

            $pid = (int) $productId;
            $qty = max(1, (int) ($item['quantity'] ?? 1));
            $requestedByProduct[$pid] = ($requestedByProduct[$pid] ?? 0) + $qty;
        }

        foreach ($requestedByProduct as $productId => $requestedQty) {
            $product = Product::query()->findOrFail($productId);
            $inventory = Inventory::query()
                ->where('product_id', $productId)
                ->lockForUpdate()
                ->first();

            $available = (int) ($inventory?->current_stock ?? 0);

            if ($available < $requestedQty) {
                throw new \DomainException(
                    "Insufficient stock for product [{$product->sku}] {$product->name}. Available: {$available}, requested: {$requestedQty}."
                );
            }
        }
    }

    /**
     * Ensure sufficient stock exists before confirming an existing pending order.
     */
    private function assertSufficientStockForOrder(Order $order): void
    {
        $alreadyDeducted = StockMovement::query()
            ->where('reference_type', Order::class)
            ->where('reference_id', $order->id)
            ->where('type', 'out')
            ->exists();

        if ($alreadyDeducted) {
            return;
        }

        $order->loadMissing('items');

        $items = $order->items->map(fn (OrderItem $item): array => [
            'product_id' => $item->product_id,
            'item_type' => $item->item_type,
            'quantity' => $item->quantity,
        ])->all();

        $this->assertSufficientStockForItems($items);
    }

    /**
     * Resolve or create a Customer ID from request data.
     *
     * @param  array<string, mixed>  $data
     */
    private function resolveCustomerId(array $data): ?int
    {
        if (! empty($data['customer_id'])) {
            return (int) $data['customer_id'];
        }

        $customerInput = is_array($data['customer'] ?? null) ? $data['customer'] : [];
        $name = trim((string) ($customerInput['name'] ?? $data['customer_name'] ?? ''));
        $whatsapp = trim((string) ($customerInput['whatsapp'] ?? $data['customer_whatsapp'] ?? ''));
        $email = trim((string) ($customerInput['email'] ?? $data['customer_email'] ?? ''));

        if ($name === '' && $whatsapp === '') {
            return null;
        }

        if ($whatsapp !== '' && $whatsapp !== '-') {
            $existing = Customer::query()->where('whatsapp', $whatsapp)->first();
            if ($existing) {
                return $existing->id;
            }
        }

        $customer = Customer::query()->create([
            'name' => $name !== '' ? $name : 'Pelanggan WhatsApp',
            'whatsapp' => $whatsapp !== '' ? $whatsapp : '-',
            'email' => $email !== '' ? $email : null,
        ]);

        return $customer->id;
    }

    /**
     * Persist optional item descriptions onto created order and invoice items.
     *
     * @param  array<int, array<string, mixed>>  $rawItems
     */
    private function syncItemDescriptions(Order $order, array $rawItems): void
    {
        $hasDescriptions = collect($rawItems)->contains(fn (array $item): bool => ! empty($item['description']));
        if (! $hasDescriptions) {
            return;
        }

        $orderItems = $order->items()->orderBy('id')->get()->values();
        $invoiceItems = $order->invoice?->items()->orderBy('id')->get()->values() ?? collect();

        foreach (array_values($rawItems) as $index => $rawItem) {
            $description = $rawItem['description'] ?? null;
            if (empty($description)) {
                continue;
            }

            if (isset($orderItems[$index])) {
                $orderItems[$index]->update(['description' => $description]);
            }

            if (isset($invoiceItems[$index])) {
                $invoiceItems[$index]->update(['description' => $description]);
            }
        }
    }

    private function normalizePerPage(mixed $value): int
    {
        $perPage = is_numeric($value) ? (int) $value : 20;

        return min(100, max(1, $perPage));
    }

    private function isTruthy(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        return in_array(strtolower(trim((string) $value)), ['1', 'true', 'yes', 'on'], true);
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }
}
