<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\Order;
use App\Models\Product;
use InvalidArgumentException;

class AgentMcpService
{
    public const SERVER_NAME = 'keehub-mcp-server';

    public const SERVER_VERSION = '1.0.0';

    /** @var array<int, string> */
    public const SUPPORTED_PROTOCOL_VERSIONS = [
        '2025-03-26',
        '2024-11-05',
    ];

    public function __construct(private readonly AgentApiService $agentApi) {}

    /**
     * Return all MCP tool definitions with JSON Schema input specifications.
     *
     * @return array<int, array<string, mixed>>
     */
    public function toolDefinitions(): array
    {
        return [
            [
                'name' => 'search_products_stock',
                'description' => 'Cari produk KeeHub berdasarkan nama/SKU/kategori serta tampilkan harga jual dan stok terkini.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'q' => [
                            'type' => 'string',
                            'description' => 'Kata kunci nama produk, SKU, atau varian (contoh: "SSD NVMe", "RTX 4060").',
                        ],
                        'category' => [
                            'type' => 'string',
                            'description' => 'ID, slug, atau nama kategori produk.',
                        ],
                        'low_stock' => [
                            'type' => 'boolean',
                            'description' => 'Set true untuk memfilter hanya barang dengan stok menipis atau habis.',
                        ],
                        'per_page' => [
                            'type' => 'integer',
                            'description' => 'Jumlah hasil maksimal (1-100, default 20).',
                        ],
                    ],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'get_low_stock_alerts',
                'description' => 'Ambil daftar peringatan barang yang stoknya menipis atau habis (current_stock <= min_stock).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'limit' => [
                            'type' => 'integer',
                            'description' => 'Batas jumlah produk yang ditampilkan (1-100, default 50).',
                        ],
                    ],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'list_orders',
                'description' => 'Lihat daftar pesanan terbaru beserta data customer, item, dan ringkasan invoice.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'status' => [
                            'type' => 'string',
                            'enum' => Order::STATUSES,
                            'description' => 'Filter berdasarkan status order.',
                        ],
                        'q' => [
                            'type' => 'string',
                            'description' => 'Cari berdasarkan kode order (ORD-...), nama customer, atau nomor WhatsApp.',
                        ],
                        'per_page' => [
                            'type' => 'integer',
                            'description' => 'Jumlah hasil per halaman (1-100, default 20).',
                        ],
                    ],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'get_order_detail',
                'description' => 'Ambil detail lengkap satu pesanan beserta item, riwayat status, dan status invoice.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'order_id' => [
                            'type' => ['integer', 'string'],
                            'description' => 'ID numerik pesanan atau kode pesanan (contoh: "ORD-20261209-0001").',
                        ],
                    ],
                    'required' => ['order_id'],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'create_invoice',
                'description' => 'Buat invoice baru dari order_id yang sudah ada ATAU langsung dari data customer + daftar item, hitung total otomatis, dan kurangi stok produk.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'order_id' => [
                            'type' => 'integer',
                            'description' => 'ID pesanan yang sudah ada (opsional jika mengirim items).',
                        ],
                        'customer_id' => [
                            'type' => 'integer',
                            'description' => 'ID customer terdaftar (opsional jika mengirim customer_name).',
                        ],
                        'customer_name' => [
                            'type' => 'string',
                            'description' => 'Nama customer baru/lama (contoh: "Mas Budi").',
                        ],
                        'customer_whatsapp' => [
                            'type' => 'string',
                            'description' => 'Nomor WhatsApp customer (contoh: "6281234567890").',
                        ],
                        'items' => [
                            'type' => 'array',
                            'description' => 'Daftar item invoice (wajib jika tanpa order_id).',
                            'items' => [
                                'type' => 'object',
                                'properties' => [
                                    'product_id' => [
                                        'type' => 'integer',
                                        'description' => 'ID produk dari katalog (opsional untuk item jasa/custom).',
                                    ],
                                    'item_type' => [
                                        'type' => 'string',
                                        'enum' => ['product', 'build', 'service', 'labor', 'customer_owned'],
                                    ],
                                    'name' => [
                                        'type' => 'string',
                                        'description' => 'Nama item (otomatis dari produk jika product_id diisi).',
                                    ],
                                    'description' => [
                                        'type' => 'string',
                                    ],
                                    'quantity' => [
                                        'type' => 'integer',
                                        'minimum' => 1,
                                    ],
                                    'price' => [
                                        'type' => 'integer',
                                        'description' => 'Harga satuan dalam Rupiah (otomatis dari harga produk jika product_id diisi).',
                                    ],
                                ],
                                'required' => ['quantity'],
                            ],
                        ],
                        'discount' => [
                            'type' => 'integer',
                            'description' => 'Nominal diskon dalam Rupiah.',
                        ],
                        'shipping' => [
                            'type' => 'integer',
                            'description' => 'Biaya ongkos kirim dalam Rupiah.',
                        ],
                        'due_date' => [
                            'type' => 'string',
                            'description' => 'Tanggal jatuh tempo format YYYY-MM-DD.',
                        ],
                        'notes' => [
                            'type' => 'string',
                            'description' => 'Catatan tambahan pada invoice.',
                        ],
                        'deduct_stock' => [
                            'type' => 'boolean',
                            'description' => 'Kurangi stok produk secara otomatis (default: true).',
                        ],
                    ],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'get_invoice_status',
                'description' => 'Cek detail & status pembayaran invoice, sisa tagihan, dan link download PDF berdasarkan invoice_id/kode atau pencarian nama customer.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'invoice_id' => [
                            'type' => ['integer', 'string'],
                            'description' => 'ID numerik invoice atau kode invoice (contoh: "INV-20261209-0001").',
                        ],
                        'code' => [
                            'type' => 'string',
                            'description' => 'Alias kode invoice (contoh: "INV-20261209-0001").',
                        ],
                        'status' => [
                            'type' => 'string',
                            'enum' => Invoice::STATUSES,
                            'description' => 'Filter status pembayaran jika mencari daftar invoice.',
                        ],
                        'q' => [
                            'type' => 'string',
                            'description' => 'Cari berdasarkan nama customer, WhatsApp, atau kode invoice.',
                        ],
                    ],
                    'additionalProperties' => false,
                ],
            ],
        ];
    }

    /**
     * Check whether a tool name is registered.
     */
    public function hasTool(string $name): bool
    {
        foreach ($this->toolDefinitions() as $tool) {
            if ($tool['name'] === $name) {
                return true;
            }
        }

        return false;
    }

    /**
     * Execute a registered MCP tool and return structured data.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    public function executeTool(string $name, array $arguments = []): array
    {
        return match ($name) {
            'search_products_stock' => $this->handleSearchProductsStock($arguments),
            'get_low_stock_alerts' => $this->handleGetLowStockAlerts($arguments),
            'list_orders' => $this->handleListOrders($arguments),
            'get_order_detail' => $this->handleGetOrderDetail($arguments),
            'create_invoice' => $this->handleCreateInvoice($arguments),
            'get_invoice_status' => $this->handleGetInvoiceStatus($arguments),
            default => throw new InvalidArgumentException("Unknown MCP tool: {$name}"),
        };
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function handleSearchProductsStock(array $arguments): array
    {
        $paginator = $this->agentApi->searchProducts($arguments);
        $products = collect($paginator->items())
            ->map(fn (Product $product): array => $this->agentApi->formatProduct($product))
            ->values()
            ->all();

        return [
            'products' => $products,
            'total' => $paginator->total(),
            'current_page' => $paginator->currentPage(),
            'per_page' => $paginator->perPage(),
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function handleGetLowStockAlerts(array $arguments): array
    {
        $limit = isset($arguments['limit']) ? (int) $arguments['limit'] : 50;
        $products = $this->agentApi->getLowStockProducts($limit)
            ->map(fn (Product $product): array => $this->agentApi->formatProduct($product))
            ->values()
            ->all();

        return [
            'count' => count($products),
            'alerts' => $products,
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function handleListOrders(array $arguments): array
    {
        $paginator = $this->agentApi->listOrders($arguments);
        $orders = collect($paginator->items())
            ->map(fn (Order $order): array => $this->agentApi->formatOrder($order))
            ->values()
            ->all();

        return [
            'orders' => $orders,
            'total' => $paginator->total(),
            'current_page' => $paginator->currentPage(),
            'per_page' => $paginator->perPage(),
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function handleGetOrderDetail(array $arguments): array
    {
        $identifier = $arguments['order_id'] ?? $arguments['code'] ?? null;
        if ($identifier === null || trim((string) $identifier) === '') {
            throw new \DomainException('Parameter order_id wajib diisi.');
        }

        $order = $this->agentApi->getOrderDetail($identifier);
        $formatted = $this->agentApi->formatOrder($order);
        $formatted['status_history'] = $order->statusHistory->map(fn ($entry): array => [
            'from_status' => $entry->from_status,
            'to_status' => $entry->to_status,
            'notes' => $entry->notes,
            'created_at' => $entry->created_at?->toIso8601String(),
        ])->values()->all();

        return [
            'order' => $formatted,
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function handleCreateInvoice(array $arguments): array
    {
        $invoice = $this->agentApi->createInvoice($arguments);

        return [
            'invoice' => $this->agentApi->formatInvoice($invoice),
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function handleGetInvoiceStatus(array $arguments): array
    {
        $identifier = $arguments['invoice_id'] ?? $arguments['code'] ?? null;

        if ($identifier !== null && trim((string) $identifier) !== '') {
            $invoice = $this->agentApi->getInvoiceDetail($identifier);

            return [
                'invoice' => $this->agentApi->formatInvoice($invoice),
            ];
        }

        $paginator = $this->agentApi->listInvoices($arguments);
        $invoices = collect($paginator->items())
            ->map(fn (Invoice $invoice): array => $this->agentApi->formatInvoice($invoice))
            ->values()
            ->all();

        return [
            'invoices' => $invoices,
            'total' => $paginator->total(),
            'current_page' => $paginator->currentPage(),
            'per_page' => $paginator->perPage(),
        ];
    }
}
