<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProjectInvoice;
use App\Models\Service;
use App\Models\Setting;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class AgentInvoiceService
{
    public const DEFAULT_PROJECT_TERMS = "1. Penyerahan source code dan akses admin dilakukan setelah kewajiban pembayaran terselesaikan.\n"
        ."2. Termasuk garansi perbaikan bug / error teknis selama 30 hari kalender sejak tanggal serah terima.\n"
        .'3. Perubahan fitur baru di luar ruang lingkup (scope) yang tertera akan dicatat sebagai addendum terpisah.';

    public function __construct(
        private readonly AgentApiService $agentApi,
        private readonly AgentCrudService $crudService,
    ) {}

    /**
     * List all invoices unified across Store Invoices (INV-...), Keetech Project Invoices (INV-KTC-...), and Service Invoices (INV-SVC-...).
     *
     * @param  array<string, mixed>  $filters
     * @return array{
     *     items: array<int, array<string, mixed>>,
     *     summary: array<string, int>,
     *     pagination: array<string, int>
     * }
     */
    public function listUnifiedInvoices(array $filters = []): array
    {
        $requestedSource = strtolower(trim((string) ($filters['source'] ?? $filters['invoice_type'] ?? 'all')));
        if (! empty($filters['project_type']) && $requestedSource === 'all' && ! isset($filters['source']) && ! isset($filters['invoice_type'])) {
            $requestedSource = 'project';
        }

        $includeStore = in_array($requestedSource, ['all', 'store', 'order'], true);
        $includeProject = in_array($requestedSource, ['all', 'project', 'keetech'], true);
        $includeService = in_array($requestedSource, ['all', 'service'], true);

        $status = strtolower(trim((string) ($filters['status'] ?? '')));
        $search = trim((string) ($filters['q'] ?? ''));
        $like = $search !== '' ? '%'.$this->escapeLike($search).'%' : '';

        /** @var Collection<int, array<string, mixed>> $merged */
        $merged = collect();

        $storeCount = 0;
        $projectCount = 0;
        $serviceCount = 0;

        if ($includeProject) {
            $projectQuery = ProjectInvoice::query()->with(['customer', 'items']);

            if ($status !== '') {
                $projectQuery->where('status', $status);
            }

            $projectType = trim((string) ($filters['project_type'] ?? ''));
            if ($projectType !== '') {
                $projectQuery->where('project_type', $projectType);
            }

            if ($like !== '') {
                $projectQuery->where(function ($sub) use ($like): void {
                    $sub->where('code', 'like', $like)
                        ->orWhere('project_name', 'like', $like)
                        ->orWhere('client_name', 'like', $like)
                        ->orWhere('client_company', 'like', $like)
                        ->orWhere('client_phone', 'like', $like)
                        ->orWhere('client_email', 'like', $like)
                        ->orWhere('notes', 'like', $like);
                });
            }

            $projectInvoices = $projectQuery->latest('id')->get();
            $projectCount = $projectInvoices->count();

            foreach ($projectInvoices as $projectInvoice) {
                $merged->push($this->formatProjectInvoice($projectInvoice));
            }
        }

        if ($includeStore) {
            $storeQuery = Invoice::query()->with(['customer', 'order:id,code,status,channel,shipping_address', 'items', 'payments']);

            if ($status !== '') {
                $storeQuery->where('status', $status);
            }

            if ($like !== '') {
                $storeQuery->where(function ($sub) use ($like): void {
                    $sub->where('code', 'like', $like)
                        ->orWhere('notes', 'like', $like)
                        ->orWhereHas('order', function ($oq) use ($like): void {
                            $oq->where('code', 'like', $like);
                        })
                        ->orWhereHas('customer', function ($cq) use ($like): void {
                            $cq->where('name', 'like', $like)
                                ->orWhere('whatsapp', 'like', $like)
                                ->orWhere('email', 'like', $like);
                        });
                });
            }

            $storeInvoices = $storeQuery->latest('id')->get();
            $storeCount = $storeInvoices->count();

            foreach ($storeInvoices as $storeInvoice) {
                $merged->push($this->formatStoreInvoiceUnified($storeInvoice));
            }
        }

        if ($includeService) {
            $serviceQuery = Service::query()
                ->with(['customer', 'items'])
                ->where(function ($sq): void {
                    $sq->whereNotNull('invoice_number')
                        ->orWhere('total_cost', '>', 0);
                });

            if ($status !== '') {
                if ($status === 'paid') {
                    $serviceQuery->where('status', 'completed');
                } elseif ($status === 'cancelled') {
                    $serviceQuery->where('status', 'cancelled');
                } elseif ($status === 'unpaid') {
                    $serviceQuery->whereNotIn('status', ['completed', 'cancelled']);
                } else {
                    $serviceQuery->where('status', $status);
                }
            }

            if ($like !== '') {
                $serviceQuery->where(function ($sub) use ($like): void {
                    $sub->where('invoice_number', 'like', $like)
                        ->orWhere('code', 'like', $like)
                        ->orWhere('company_name', 'like', $like)
                        ->orWhere('device_name', 'like', $like)
                        ->orWhereHas('customer', function ($cq) use ($like): void {
                            $cq->where('name', 'like', $like)
                                ->orWhere('whatsapp', 'like', $like);
                        });
                });
            }

            $services = $serviceQuery->latest('id')->get();
            $serviceCount = $services->count();

            foreach ($services as $service) {
                $merged->push($this->formatServiceInvoiceUnified($service));
            }
        }

        $sorted = $merged->sortByDesc(fn (array $row): string => ($row['created_at'] ?? '').'#'.str_pad((string) ($row['id'] ?? 0), 10, '0', STR_PAD_LEFT))->values();

        $totalBilled = (int) $sorted->sum('total');
        $totalPaid = (int) $sorted->sum('paid_amount');
        $totalRemaining = (int) $sorted->sum('remaining_amount');

        $perPage = min(100, max(1, (int) ($filters['per_page'] ?? $filters['limit'] ?? 25)));
        $currentPage = max(1, (int) ($filters['page'] ?? 1));
        $total = $sorted->count();
        $lastPage = max(1, (int) ceil($total / $perPage));
        $items = $sorted->forPage($currentPage, $perPage)->values()->all();

        return [
            'items' => $items,
            'summary' => [
                'total_count' => $total,
                'project_invoices_count' => $projectCount,
                'store_invoices_count' => $storeCount,
                'service_invoices_count' => $serviceCount,
                'total_billed' => $totalBilled,
                'total_paid' => $totalPaid,
                'total_remaining' => $totalRemaining,
            ],
            'pagination' => [
                'current_page' => $currentPage,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => $lastPage,
            ],
        ];
    }

    /**
     * Paginated list of Keetech Project Invoices (/admin/project-invoices).
     *
     * @param  array<string, mixed>  $filters
     */
    public function listProjectInvoices(array $filters = []): LengthAwarePaginator
    {
        $query = ProjectInvoice::query()->with(['customer', 'items']);

        $status = trim((string) ($filters['status'] ?? ''));
        if ($status !== '') {
            $query->where('status', $status);
        }

        $projectType = trim((string) ($filters['project_type'] ?? ''));
        if ($projectType !== '') {
            $query->where('project_type', $projectType);
        }

        $search = trim((string) ($filters['q'] ?? ''));
        if ($search !== '') {
            $like = '%'.$this->escapeLike($search).'%';
            $query->where(function ($sub) use ($like): void {
                $sub->where('code', 'like', $like)
                    ->orWhere('project_name', 'like', $like)
                    ->orWhere('client_name', 'like', $like)
                    ->orWhere('client_company', 'like', $like)
                    ->orWhere('client_phone', 'like', $like)
                    ->orWhere('client_email', 'like', $like)
                    ->orWhere('notes', 'like', $like);
            });
        }

        $perPage = min(100, max(1, (int) ($filters['per_page'] ?? 20)));

        return $query->latest('id')->paginate($perPage);
    }

    /**
     * Find a ProjectInvoice by numeric ID or INV-KTC-... code.
     */
    public function getProjectInvoiceDetail(int|string $identifier): ProjectInvoice
    {
        $relations = ['customer', 'items'];

        if (is_int($identifier) || ctype_digit((string) $identifier)) {
            $invoice = ProjectInvoice::query()->with($relations)->find((int) $identifier);
            if ($invoice) {
                return $invoice;
            }
        }

        return ProjectInvoice::query()
            ->with($relations)
            ->where('code', (string) $identifier)
            ->firstOrFail();
    }

    /**
     * Create a new Keetech Project Invoice (/admin/project-invoices).
     *
     * @param  array<string, mixed>  $payload
     */
    public function createProjectInvoice(array $payload): ProjectInvoice
    {
        $normalized = $this->normalizeProjectInvoiceItemsInput($payload);
        if (isset($normalized['status']) && is_string($normalized['status'])) {
            $normalized['status'] = $this->normalizeProjectStatus($normalized['status']);
        }

        $validated = Validator::make($normalized, [
            'customer_id' => ['nullable', 'integer', 'exists:customers,id'],
            'project_name' => ['required', 'string', 'max:255'],
            'project_type' => ['nullable', 'string', Rule::in(array_keys(ProjectInvoice::PROJECT_TYPES))],
            'client_name' => ['required_without:customer_id', 'nullable', 'string', 'max:255'],
            'client_company' => ['nullable', 'string', 'max:255'],
            'client_email' => ['nullable', 'email', 'max:255'],
            'client_phone' => ['nullable', 'string', 'max:50'],
            'client_address' => ['nullable', 'string', 'max:2000'],
            'invoice_date' => ['nullable', 'date'],
            'due_date' => ['nullable', 'date'],
            'payment_term' => ['nullable', 'string', Rule::in(array_keys(ProjectInvoice::PAYMENT_TERMS))],
            'payment_term_label' => ['nullable', 'string', 'max:255'],
            'discount' => ['nullable', 'integer', 'min:0'],
            'tax' => ['nullable', 'integer', 'min:0'],
            'paid_amount' => ['nullable', 'integer', 'min:0'],
            'status' => ['nullable', 'string', Rule::in(array_keys(ProjectInvoice::STATUSES))],
            'bank_name' => ['nullable', 'string', 'max:100'],
            'bank_account_number' => ['nullable', 'string', 'max:100'],
            'bank_account_holder' => ['nullable', 'string', 'max:255'],
            'signer_name' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'terms' => ['nullable', 'string', 'max:5000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.item_name' => ['required', 'string', 'max:255'],
            'items.*.description' => ['nullable', 'string', 'max:3000'],
            'items.*.quantity' => ['nullable', 'integer', 'min:1'],
            'items.*.unit' => ['nullable', 'string', 'max:50'],
            'items.*.price' => ['required', 'integer', 'min:0'],
        ])->validate();

        return DB::transaction(function () use ($validated): ProjectInvoice {
            $customer = ! empty($validated['customer_id'])
                ? Customer::query()->find((int) $validated['customer_id'])
                : null;

            $clientName = trim((string) ($validated['client_name'] ?? $customer?->name ?? 'Klien'));
            $clientPhone = $validated['client_phone'] ?? $customer?->whatsapp;
            $clientEmail = $validated['client_email'] ?? $customer?->email;

            $subtotal = 0;
            $preparedItems = [];

            foreach (array_values($validated['items']) as $index => $item) {
                $qty = max(1, (int) ($item['quantity'] ?? 1));
                $price = max(0, (int) $item['price']);
                $lineTotal = $qty * $price;
                $subtotal += $lineTotal;

                $preparedItems[] = [
                    'item_name' => $item['item_name'],
                    'description' => $item['description'] ?? null,
                    'quantity' => $qty,
                    'unit' => $item['unit'] ?? 'Paket',
                    'price' => $price,
                    'total' => $lineTotal,
                    'sort_order' => $index + 1,
                ];
            }

            $discount = max(0, (int) ($validated['discount'] ?? 0));
            $tax = max(0, (int) ($validated['tax'] ?? 0));
            $total = max(0, $subtotal - $discount + $tax);

            $status = $validated['status'] ?? null;
            $paidAmount = array_key_exists('paid_amount', $validated) && $validated['paid_amount'] !== null
                ? max(0, (int) $validated['paid_amount'])
                : null;

            if ($status === 'paid' && $paidAmount === null) {
                $paidAmount = $total;
            }

            $paidAmount ??= 0;

            if ($status === null) {
                if ($total > 0 && $paidAmount >= $total) {
                    $status = 'paid';
                } elseif ($paidAmount > 0) {
                    $status = 'partial';
                } else {
                    $status = 'unpaid';
                }
            }

            $projectInvoice = ProjectInvoice::query()->create([
                'customer_id' => $customer?->id,
                'project_name' => $validated['project_name'],
                'project_type' => $validated['project_type'] ?? 'website',
                'client_name' => $clientName,
                'client_company' => $validated['client_company'] ?? null,
                'client_email' => $clientEmail,
                'client_phone' => $clientPhone,
                'client_address' => $validated['client_address'] ?? null,
                'invoice_date' => $validated['invoice_date'] ?? now()->toDateString(),
                'due_date' => $validated['due_date'] ?? now()->addDays(14)->toDateString(),
                'payment_term' => $validated['payment_term'] ?? 'full',
                'payment_term_label' => $validated['payment_term_label'] ?? null,
                'subtotal' => $subtotal,
                'discount' => $discount,
                'tax' => $tax,
                'total' => $total,
                'paid_amount' => $paidAmount,
                'status' => $status,
                'bank_name' => $validated['bank_name'] ?? (Setting::get('bank_name') ?: 'BCA'),
                'bank_account_number' => $validated['bank_account_number'] ?? (Setting::get('bank_account_number') ?: '8030808861'),
                'bank_account_holder' => $validated['bank_account_holder'] ?? (Setting::get('bank_account_holder') ?: 'KEETECH IT SOLUTION'),
                'signer_name' => $validated['signer_name'] ?? 'Keetech Finance & Billing',
                'notes' => $validated['notes'] ?? null,
                'terms' => $validated['terms'] ?? self::DEFAULT_PROJECT_TERMS,
            ]);

            foreach ($preparedItems as $preparedItem) {
                $projectInvoice->items()->create($preparedItem);
            }

            return $projectInvoice->fresh(['customer', 'items']) ?? $projectInvoice;
        });
    }

    /**
     * Update an existing Keetech Project Invoice (header fields, status, and/or items).
     *
     * @param  array<string, mixed>  $payload
     */
    public function updateProjectInvoice(int|string $identifier, array $payload): ProjectInvoice
    {
        $projectInvoice = $this->getProjectInvoiceDetail($identifier);
        $normalized = $this->normalizeProjectInvoiceItemsInput($payload);
        if (isset($normalized['status']) && is_string($normalized['status'])) {
            $normalized['status'] = $this->normalizeProjectStatus($normalized['status']);
        }

        $validated = Validator::make($normalized, [
            'customer_id' => ['sometimes', 'nullable', 'integer', 'exists:customers,id'],
            'project_name' => ['sometimes', 'required', 'string', 'max:255'],
            'project_type' => ['sometimes', 'string', Rule::in(array_keys(ProjectInvoice::PROJECT_TYPES))],
            'client_name' => ['sometimes', 'required', 'string', 'max:255'],
            'client_company' => ['sometimes', 'nullable', 'string', 'max:255'],
            'client_email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'client_phone' => ['sometimes', 'nullable', 'string', 'max:50'],
            'client_address' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'invoice_date' => ['sometimes', 'date'],
            'due_date' => ['sometimes', 'nullable', 'date'],
            'payment_term' => ['sometimes', 'string', Rule::in(array_keys(ProjectInvoice::PAYMENT_TERMS))],
            'payment_term_label' => ['sometimes', 'nullable', 'string', 'max:255'],
            'discount' => ['sometimes', 'integer', 'min:0'],
            'tax' => ['sometimes', 'integer', 'min:0'],
            'paid_amount' => ['sometimes', 'integer', 'min:0'],
            'status' => ['sometimes', 'string', Rule::in(array_keys(ProjectInvoice::STATUSES))],
            'bank_name' => ['sometimes', 'nullable', 'string', 'max:100'],
            'bank_account_number' => ['sometimes', 'nullable', 'string', 'max:100'],
            'bank_account_holder' => ['sometimes', 'nullable', 'string', 'max:255'],
            'signer_name' => ['sometimes', 'string', 'max:255'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'terms' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'items' => ['sometimes', 'array', 'min:1'],
            'items.*.item_name' => ['required_with:items', 'string', 'max:255'],
            'items.*.description' => ['nullable', 'string', 'max:3000'],
            'items.*.quantity' => ['nullable', 'integer', 'min:1'],
            'items.*.unit' => ['nullable', 'string', 'max:50'],
            'items.*.price' => ['required_with:items', 'integer', 'min:0'],
        ])->validate();

        return DB::transaction(function () use ($projectInvoice, $validated): ProjectInvoice {
            $subtotal = $projectInvoice->subtotal;

            if (array_key_exists('items', $validated)) {
                $subtotal = 0;
                $projectInvoice->items()->delete();

                foreach (array_values($validated['items']) as $index => $item) {
                    $qty = max(1, (int) ($item['quantity'] ?? 1));
                    $price = max(0, (int) $item['price']);
                    $lineTotal = $qty * $price;
                    $subtotal += $lineTotal;

                    $projectInvoice->items()->create([
                        'item_name' => $item['item_name'],
                        'description' => $item['description'] ?? null,
                        'quantity' => $qty,
                        'unit' => $item['unit'] ?? 'Paket',
                        'price' => $price,
                        'total' => $lineTotal,
                        'sort_order' => $index + 1,
                    ]);
                }
            }

            $updates = collect($validated)->except(['items'])->all();
            $discount = array_key_exists('discount', $updates) ? max(0, (int) $updates['discount']) : $projectInvoice->discount;
            $tax = array_key_exists('tax', $updates) ? max(0, (int) $updates['tax']) : $projectInvoice->tax;
            $total = max(0, $subtotal - $discount + $tax);

            $updates['subtotal'] = $subtotal;
            $updates['total'] = $total;

            if (($updates['status'] ?? null) === 'paid' && ! array_key_exists('paid_amount', $updates)) {
                $updates['paid_amount'] = $total;
            } elseif (($updates['status'] ?? null) === 'unpaid' && ! array_key_exists('paid_amount', $updates)) {
                $updates['paid_amount'] = 0;
            }

            $projectInvoice->update($updates);

            return $projectInvoice->fresh(['customer', 'items']) ?? $projectInvoice;
        });
    }

    /**
     * Update status (and paid_amount) of a ProjectInvoice.
     *
     * @param  array<string, mixed>  $payload
     */
    public function updateProjectInvoiceStatus(int|string $identifier, array $payload): ProjectInvoice
    {
        $normalized = $payload;
        if (isset($normalized['status']) && is_string($normalized['status'])) {
            $normalized['status'] = $this->normalizeProjectStatus($normalized['status']);
        }

        $validated = Validator::make($normalized, [
            'status' => ['required', 'string', Rule::in(array_keys(ProjectInvoice::STATUSES))],
            'paid_amount' => ['nullable', 'integer', 'min:0'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ])->validate();

        $projectInvoice = $this->getProjectInvoiceDetail($identifier);

        $updates = [
            'status' => $validated['status'],
        ];

        if (array_key_exists('paid_amount', $validated) && $validated['paid_amount'] !== null) {
            $updates['paid_amount'] = (int) $validated['paid_amount'];
        } elseif ($validated['status'] === 'paid') {
            $updates['paid_amount'] = $projectInvoice->total;
        } elseif ($validated['status'] === 'unpaid') {
            $updates['paid_amount'] = 0;
        }

        if (array_key_exists('notes', $validated) && $validated['notes'] !== null) {
            $updates['notes'] = $validated['notes'];
        }

        $projectInvoice->update($updates);

        return $projectInvoice->fresh(['customer', 'items']) ?? $projectInvoice;
    }

    /**
     * Delete a Keetech Project Invoice.
     *
     * @return array<string, mixed>
     */
    public function deleteProjectInvoice(int|string $identifier): array
    {
        $projectInvoice = $this->getProjectInvoiceDetail($identifier);
        $summary = [
            'id' => $projectInvoice->id,
            'code' => $projectInvoice->code,
            'invoice_type' => 'project',
            'project_name' => $projectInvoice->project_name,
            'client_name' => $projectInvoice->client_name,
        ];

        $projectInvoice->delete();

        return $summary;
    }

    /**
     * Update an existing Store/Order Invoice (header fields, items, and/or status).
     *
     * @param  array<string, mixed>  $payload
     */
    public function updateStoreInvoice(int|string $identifier, array $payload): Invoice
    {
        $invoice = $this->agentApi->getInvoiceDetail($identifier);
        if (isset($payload['status']) && is_string($payload['status'])) {
            $payload['status'] = $this->normalizeStoreStatus($payload['status']);
        }

        $validated = Validator::make($payload, [
            'customer_id' => ['sometimes', 'nullable', 'integer', 'exists:customers,id'],
            'discount' => ['sometimes', 'integer', 'min:0'],
            'shipping' => ['sometimes', 'integer', 'min:0'],
            'shipping_cost' => ['sometimes', 'integer', 'min:0'],
            'due_date' => ['sometimes', 'nullable', 'date'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'status' => ['sometimes', 'string', Rule::in(Invoice::STATUSES)],
            'paid_amount' => ['sometimes', 'integer', 'min:0'],
            'payment_method' => ['sometimes', 'string', Rule::in(Payment::METHODS)],
            'payment_reference' => ['sometimes', 'nullable', 'string', 'max:255'],
            'items' => ['sometimes', 'array', 'min:1'],
            'items.*.product_id' => ['nullable', 'integer', 'exists:products,id'],
            'items.*.item_type' => ['nullable', 'string', Rule::in(OrderItem::TYPES)],
            'items.*.name' => ['required_without:items.*.product_id', 'nullable', 'string', 'max:255'],
            'items.*.description' => ['nullable', 'string', 'max:1000'],
            'items.*.quantity' => ['required_with:items', 'integer', 'min:1'],
            'items.*.price' => ['required_without:items.*.product_id', 'nullable', 'integer', 'min:0'],
        ])->validate();

        return DB::transaction(function () use ($invoice, $validated): Invoice {
            $order = $invoice->order()->first();
            $subtotal = $invoice->subtotal;

            if (array_key_exists('items', $validated)) {
                $subtotal = 0;
                $invoice->items()->delete();
                $order?->items()->delete();

                foreach ($validated['items'] as $rawItem) {
                    $product = ! empty($rawItem['product_id'])
                        ? Product::query()->findOrFail((int) $rawItem['product_id'])
                        : null;
                    $qty = max(1, (int) ($rawItem['quantity'] ?? 1));
                    $price = (int) ($rawItem['price'] ?? $product?->price ?? 0);
                    $lineTotal = $qty * $price;
                    $subtotal += $lineTotal;
                    $name = $rawItem['name'] ?? $product?->name ?? 'Item';
                    $description = $rawItem['description'] ?? null;

                    $invoice->items()->create([
                        'name' => $name,
                        'description' => $description,
                        'quantity' => $qty,
                        'price' => $price,
                        'total' => $lineTotal,
                    ]);

                    $order?->items()->create([
                        'item_type' => $rawItem['item_type'] ?? 'product',
                        'product_id' => $product?->id,
                        'name' => $name,
                        'description' => $description,
                        'quantity' => $qty,
                        'price' => $price,
                        'total' => $lineTotal,
                        'affects_stock' => ($rawItem['item_type'] ?? 'product') !== 'customer_owned',
                    ]);
                }
            }

            $discount = array_key_exists('discount', $validated) ? (int) $validated['discount'] : $invoice->discount;
            $shipping = array_key_exists('shipping', $validated)
                ? (int) $validated['shipping']
                : (array_key_exists('shipping_cost', $validated) ? (int) $validated['shipping_cost'] : $invoice->shipping);
            $total = max(0, $subtotal - $discount + $shipping);

            $invoiceUpdates = [
                'subtotal' => $subtotal,
                'discount' => $discount,
                'shipping' => $shipping,
                'total' => $total,
            ];

            if (array_key_exists('customer_id', $validated)) {
                $invoiceUpdates['customer_id'] = $validated['customer_id'];
            }
            if (array_key_exists('due_date', $validated)) {
                $invoiceUpdates['due_date'] = $validated['due_date'];
            }
            if (array_key_exists('notes', $validated)) {
                $invoiceUpdates['notes'] = $validated['notes'];
            }

            $invoice->update($invoiceUpdates);

            if ($order) {
                $orderUpdates = [
                    'subtotal' => $subtotal,
                    'discount' => $discount,
                    'shipping_cost' => $shipping,
                    'total' => $total,
                ];
                if (array_key_exists('customer_id', $validated)) {
                    $orderUpdates['customer_id'] = $validated['customer_id'];
                }
                if (array_key_exists('notes', $validated)) {
                    $orderUpdates['notes'] = $validated['notes'];
                }
                $order->update($orderUpdates);
            }

            if (array_key_exists('status', $validated) || array_key_exists('paid_amount', $validated)) {
                $this->applyStoreInvoiceStatusAndPayments(
                    invoice: $invoice,
                    targetStatus: $validated['status'] ?? null,
                    targetPaidAmount: $validated['paid_amount'] ?? null,
                    method: $validated['payment_method'] ?? 'transfer',
                    reference: $validated['payment_reference'] ?? null,
                    notes: $validated['notes'] ?? null,
                );
            }

            return $invoice->fresh(['customer', 'order:id,code,status,channel,shipping_address', 'items', 'payments']) ?? $invoice;
        });
    }

    /**
     * Update status and sync Payment records on a Store Invoice.
     *
     * @param  array<string, mixed>  $payload
     */
    public function updateStoreInvoiceStatus(int|string $identifier, array $payload): Invoice
    {
        $normalized = $payload;
        if (isset($normalized['status']) && is_string($normalized['status'])) {
            $normalized['status'] = $this->normalizeStoreStatus($normalized['status']);
        }

        $validated = Validator::make($normalized, [
            'status' => ['required', 'string', Rule::in(Invoice::STATUSES)],
            'paid_amount' => ['nullable', 'integer', 'min:0'],
            'payment_method' => ['nullable', 'string', Rule::in(Payment::METHODS)],
            'payment_reference' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ])->validate();

        $invoice = $this->agentApi->getInvoiceDetail($identifier);

        return DB::transaction(function () use ($invoice, $validated): Invoice {
            if (array_key_exists('notes', $validated) && $validated['notes'] !== null) {
                $invoice->update(['notes' => $validated['notes']]);
            }

            $this->applyStoreInvoiceStatusAndPayments(
                invoice: $invoice,
                targetStatus: $validated['status'],
                targetPaidAmount: $validated['paid_amount'] ?? null,
                method: $validated['payment_method'] ?? 'transfer',
                reference: $validated['payment_reference'] ?? null,
                notes: $validated['notes'] ?? 'Updated status via Keetech Agent',
            );

            return $invoice->fresh(['customer', 'order:id,code,status,channel,shipping_address', 'items', 'payments']) ?? $invoice;
        });
    }

    /**
     * Delete a Store Invoice (and optionally cancel its underlying pending/confirmed order to reverse stock).
     *
     * @return array<string, mixed>
     */
    public function deleteStoreInvoice(int|string $identifier, bool $cancelOrder = true): array
    {
        $invoice = $this->agentApi->getInvoiceDetail($identifier);

        return DB::transaction(function () use ($invoice, $cancelOrder): array {
            $summary = [
                'id' => $invoice->id,
                'code' => $invoice->code,
                'invoice_type' => 'store',
                'order_id' => $invoice->order_id,
            ];

            $order = $invoice->order()->first();
            if ($cancelOrder && $order && OrderService::canTransition($order->status, 'cancelled')) {
                OrderService::setStatus($order, 'cancelled', "Order cancelled because invoice {$invoice->code} was deleted via Agent API");
            }

            $invoice->delete();

            return $summary;
        });
    }

    /**
     * Determine whether an identifier or payload refers to a ProjectInvoice (INV-KTC-...).
     */
    public function isProjectTarget(int|string|null $identifier = null, ?string $explicitType = null): bool
    {
        $type = strtolower(trim((string) $explicitType));
        if (in_array($type, ['project', 'keetech', 'project_invoice'], true)) {
            return true;
        }
        if (in_array($type, ['store', 'order', 'store_invoice'], true)) {
            return false;
        }

        $idStr = strtoupper(trim((string) $identifier));

        return str_starts_with($idStr, 'INV-KTC');
    }

    /**
     * Polymorphic invoice lookup across ProjectInvoice, Store Invoice, and Service Invoice.
     *
     * @return array<string, mixed>
     */
    public function findAnyInvoiceFormatted(int|string $identifier, ?string $explicitType = null): array
    {
        $idStr = strtoupper(trim((string) $identifier));

        if ($this->isProjectTarget($identifier, $explicitType)) {
            return $this->formatProjectInvoice($this->getProjectInvoiceDetail($identifier));
        }

        if (str_starts_with($idStr, 'INV-SVC') || str_starts_with($idStr, 'SVC') || strtolower((string) $explicitType) === 'service') {
            $service = Service::query()
                ->with(['customer', 'items'])
                ->where('invoice_number', (string) $identifier)
                ->orWhere('code', (string) $identifier)
                ->when(ctype_digit((string) $identifier), fn ($q) => $q->orWhere('id', (int) $identifier))
                ->firstOrFail();

            return $this->formatServiceInvoiceUnified($service);
        }

        try {
            return $this->formatStoreInvoiceUnified($this->agentApi->getInvoiceDetail($identifier));
        } catch (ModelNotFoundException $e) {
            if ($explicitType === null) {
                return $this->formatProjectInvoice($this->getProjectInvoiceDetail($identifier));
            }

            throw $e;
        }
    }

    /**
     * Polymorphic update across ProjectInvoice (INV-KTC-...), Store Invoice (INV-...), and Service Invoice (INV-SVC-...).
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function updateAnyInvoiceFormatted(int|string $identifier, array $payload, ?string $explicitType = null): array
    {
        $idStr = strtoupper(trim((string) $identifier));

        if ($this->isProjectTarget($identifier, $explicitType)
            || ($explicitType === null && (! empty($payload['project_name']) || ! empty($payload['payment_term']) || ! empty($payload['client_company'])))) {
            return $this->formatProjectInvoice($this->updateProjectInvoice($identifier, $payload));
        }

        if (str_starts_with($idStr, 'INV-SVC') || str_starts_with($idStr, 'SVC') || strtolower((string) $explicitType) === 'service') {
            return $this->formatServiceInvoiceUnified($this->crudService->updateService($identifier, $payload));
        }

        try {
            return $this->formatStoreInvoiceUnified($this->updateStoreInvoice($identifier, $payload));
        } catch (ModelNotFoundException $e) {
            if ($explicitType === null) {
                return $this->formatProjectInvoice($this->updateProjectInvoice($identifier, $payload));
            }

            throw $e;
        }
    }

    /**
     * Polymorphic status update across ProjectInvoice (INV-KTC-...), Store Invoice (INV-...), and Service Invoice (INV-SVC-...).
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function updateAnyInvoiceStatusFormatted(int|string $identifier, array $payload, ?string $explicitType = null): array
    {
        $idStr = strtoupper(trim((string) $identifier));

        if ($this->isProjectTarget($identifier, $explicitType)) {
            return $this->formatProjectInvoice($this->updateProjectInvoiceStatus($identifier, $payload));
        }

        if (str_starts_with($idStr, 'INV-SVC') || str_starts_with($idStr, 'SVC') || strtolower((string) $explicitType) === 'service') {
            return $this->formatServiceInvoiceUnified($this->crudService->updateServiceStatus($identifier, $payload));
        }

        try {
            return $this->formatStoreInvoiceUnified($this->updateStoreInvoiceStatus($identifier, $payload));
        } catch (ModelNotFoundException $e) {
            if ($explicitType === null) {
                return $this->formatProjectInvoice($this->updateProjectInvoiceStatus($identifier, $payload));
            }

            throw $e;
        }
    }

    /**
     * Polymorphic delete across ProjectInvoice, Store Invoice, and Service Invoice.
     *
     * @return array<string, mixed>
     */
    public function deleteAnyInvoice(int|string $identifier, ?string $explicitType = null, bool $cancelOrder = true): array
    {
        $idStr = strtoupper(trim((string) $identifier));

        if ($this->isProjectTarget($identifier, $explicitType)) {
            return $this->deleteProjectInvoice($identifier);
        }

        if (str_starts_with($idStr, 'INV-SVC') || str_starts_with($idStr, 'SVC') || strtolower((string) $explicitType) === 'service') {
            return array_merge(['invoice_type' => 'service'], $this->crudService->deleteService($identifier));
        }

        try {
            return $this->deleteStoreInvoice($identifier, $cancelOrder);
        } catch (ModelNotFoundException $e) {
            if ($explicitType === null) {
                return $this->deleteProjectInvoice($identifier);
            }

            throw $e;
        }
    }

    /**
     * Generate a temporary signed URL to stream/download a ProjectInvoice PDF.
     */
    public function generateProjectInvoiceSignedPdfUrl(ProjectInvoice $projectInvoice, int $ttlMinutes = 60): string
    {
        return URL::temporarySignedRoute(
            'api.v1.project-invoices.pdf.stream',
            now()->addMinutes($ttlMinutes),
            ['projectInvoice' => $projectInvoice->id]
        );
    }

    /**
     * Format a Keetech ProjectInvoice for JSON serialization.
     *
     * @return array<string, mixed>
     */
    public function formatProjectInvoice(ProjectInvoice $invoice): array
    {
        return [
            'id' => $invoice->id,
            'invoice_type' => 'project',
            'source_label' => 'Invoice Project (Keetech IT Solution)',
            'code' => $invoice->code,
            'title' => $invoice->project_name,
            'project_name' => $invoice->project_name,
            'project_type' => $invoice->project_type,
            'project_type_label' => $invoice->projectTypeLabel(),
            'payment_term' => $invoice->payment_term,
            'payment_term_label' => $invoice->paymentTermLabel(),
            'status' => $invoice->status,
            'status_label' => ProjectInvoice::STATUSES[$invoice->status] ?? ucfirst($invoice->status),
            'client_name' => $invoice->client_name,
            'client_company' => $invoice->client_company,
            'client_email' => $invoice->client_email,
            'client_phone' => $invoice->client_phone,
            'client_address' => $invoice->client_address,
            'customer_id' => $invoice->customer_id,
            'invoice_date' => $invoice->invoice_date?->toDateString(),
            'due_date' => $invoice->due_date?->toDateString(),
            'subtotal' => $invoice->subtotal,
            'discount' => $invoice->discount,
            'tax' => $invoice->tax,
            'total' => $invoice->total,
            'paid_amount' => $invoice->paid_amount,
            'remaining_amount' => $invoice->remainingAmount(),
            'bank_name' => $invoice->bank_name,
            'bank_account_number' => $invoice->bank_account_number,
            'bank_account_holder' => $invoice->bank_account_holder,
            'signer_name' => $invoice->signer_name,
            'notes' => $invoice->notes,
            'terms' => $invoice->terms,
            'public_pdf_url' => route('project-invoice.public.pdf', $invoice),
            'pdf_url' => $this->generateProjectInvoiceSignedPdfUrl($invoice),
            'admin_url' => url('/admin/project-invoices/'.$invoice->id.'/edit'),
            'items' => $invoice->relationLoaded('items')
                ? $invoice->items->map(fn ($item): array => [
                    'id' => $item->id,
                    'item_name' => $item->item_name,
                    'name' => $item->item_name,
                    'description' => $item->description,
                    'quantity' => $item->quantity,
                    'unit' => $item->unit,
                    'price' => $item->price,
                    'total' => $item->total,
                    'sort_order' => $item->sort_order,
                ])->values()->all()
                : [],
            'created_at' => $invoice->created_at?->toIso8601String(),
            'updated_at' => $invoice->updated_at?->toIso8601String(),
        ];
    }

    /**
     * Format a Store Invoice with unified metadata fields alongside existing fields.
     *
     * @return array<string, mixed>
     */
    public function formatStoreInvoiceUnified(Invoice $invoice): array
    {
        $formatted = $this->agentApi->formatInvoice($invoice);

        return array_merge([
            'invoice_type' => 'store',
            'source_label' => 'Invoice Toko / Order (KeeHub)',
            'title' => $invoice->order ? 'Order '.$invoice->order->code : 'Order Invoice '.$invoice->code,
            'client_name' => $invoice->customer?->name ?? 'Pelanggan Umum',
            'client_company' => null,
        ], $formatted);
    }

    /**
     * Format a Service Invoice for unified reading.
     *
     * @return array<string, mixed>
     */
    public function formatServiceInvoiceUnified(Service $service): array
    {
        $total = $service->total_cost > 0 ? $service->total_cost : $service->invoiceTotal();
        $isPaid = $service->status === 'completed';

        return [
            'id' => $service->id,
            'invoice_type' => 'service',
            'source_label' => 'Invoice Servis IT',
            'code' => $service->invoice_number ?: $service->code,
            'service_code' => $service->code,
            'title' => ($service->device_name ?: 'Servis IT').' ('.$service->service_type.')',
            'status' => $isPaid ? 'paid' : ($service->status === 'cancelled' ? 'cancelled' : 'unpaid'),
            'service_status' => $service->status,
            'client_name' => $service->customer?->name ?? 'Pelanggan Servis',
            'client_company' => $service->company_name,
            'client_phone' => $service->customer?->whatsapp,
            'subtotal' => $total,
            'discount' => 0,
            'total' => $total,
            'paid_amount' => $isPaid ? $total : 0,
            'remaining_amount' => $isPaid ? 0 : $total,
            'due_date' => $service->due_date?->toDateString(),
            'notes' => $service->notes,
            'public_pdf_url' => route('service.public.invoice.pdf', $service),
            'pdf_url' => route('service.public.invoice.pdf', $service),
            'items' => $service->relationLoaded('items')
                ? $service->items->map(fn ($item): array => [
                    'id' => $item->id,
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

    /**
     * Accept either `item_name` or `name` in project invoice items payload for LLM ergonomics.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function normalizeProjectInvoiceItemsInput(array $payload): array
    {
        if (! isset($payload['items']) || ! is_array($payload['items'])) {
            return $payload;
        }

        foreach ($payload['items'] as $idx => $item) {
            if (is_array($item) && empty($item['item_name']) && ! empty($item['name'])) {
                $payload['items'][$idx]['item_name'] = $item['name'];
            }
        }

        return $payload;
    }

    /**
     * Synchronize Store Invoice status and Payment records cleanly so Filament's recalculateStatus stays consistent.
     */
    private function applyStoreInvoiceStatusAndPayments(
        Invoice $invoice,
        ?string $targetStatus,
        ?int $targetPaidAmount,
        string $method = 'transfer',
        ?string $reference = null,
        ?string $notes = null,
    ): void {
        $invoice->refresh();

        if ($targetStatus === 'void' || $targetStatus === 'refunded') {
            $invoice->update(['status' => $targetStatus]);

            return;
        }

        if ($targetStatus === 'unpaid' && $targetPaidAmount === null) {
            $invoice->payments()->delete();
            $invoice->update([
                'paid_amount' => 0,
                'status' => 'unpaid',
            ]);

            return;
        }

        if ($targetStatus === 'paid' && $targetPaidAmount === null) {
            $targetPaidAmount = $invoice->total;
        }

        if ($targetPaidAmount !== null) {
            $targetPaidAmount = min($invoice->total, max(0, $targetPaidAmount));
            $currentPaid = (int) $invoice->payments()->sum('amount');

            if ($targetPaidAmount > $currentPaid) {
                $delta = $targetPaidAmount - $currentPaid;
                if ($invoice->status === 'void') {
                    $invoice->update(['status' => 'unpaid']);
                }
                PaymentService::record(
                    $invoice,
                    $method,
                    $delta,
                    now()->toDateString(),
                    $reference,
                    $notes ?? 'Payment recorded via Keetech Agent'
                );
            } elseif ($targetPaidAmount < $currentPaid) {
                $invoice->payments()->delete();
                if ($targetPaidAmount > 0) {
                    $invoice->update(['paid_amount' => 0, 'status' => 'unpaid']);
                    PaymentService::record(
                        $invoice,
                        $method,
                        $targetPaidAmount,
                        now()->toDateString(),
                        $reference,
                        $notes ?? 'Adjusted payment via Keetech Agent'
                    );
                } else {
                    $invoice->update(['paid_amount' => 0, 'status' => 'unpaid']);
                }
            } elseif ($invoice->total === 0 && $targetStatus === 'paid') {
                $invoice->update(['status' => 'paid']);
            } else {
                $invoice->recalculateStatus();
            }

            return;
        }

        if ($targetStatus !== null) {
            $invoice->update(['status' => $targetStatus]);
        }
    }

    private function normalizeProjectStatus(string $status): string
    {
        $clean = strtolower(trim($status));

        return match ($clean) {
            'lunas', 'sudah bayar', 'sudah lunas' => 'paid',
            'belum lunas', 'belum bayar', 'tagihan' => 'unpaid',
            'dp', 'sebagian', 'cicil', 'cicilan', 'termin' => 'partial',
            'batal', 'dibatalkan', 'void', 'cancel' => 'cancelled',
            'draf' => 'draft',
            default => $clean,
        };
    }

    private function normalizeStoreStatus(string $status): string
    {
        $clean = strtolower(trim($status));

        return match ($clean) {
            'lunas', 'sudah bayar', 'sudah lunas' => 'paid',
            'belum lunas', 'belum bayar', 'draft' => 'unpaid',
            'dp', 'sebagian', 'cicil', 'cicilan' => 'partial',
            'batal', 'dibatalkan', 'cancelled', 'cancel' => 'void',
            'refund', 'dikembalikan' => 'refunded',
            default => $clean,
        };
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }
}
