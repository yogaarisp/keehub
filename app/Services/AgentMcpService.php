<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProjectInvoice;
use InvalidArgumentException;

class AgentMcpService
{
    public const SERVER_NAME = 'keehub-mcp-server';

    public const SERVER_VERSION = '1.1.0';

    /** @var array<int, string> */
    public const SUPPORTED_PROTOCOL_VERSIONS = [
        '2025-03-26',
        '2024-11-05',
    ];

    public function __construct(
        private readonly AgentApiService $agentApi,
        private readonly AgentInvoiceService $invoiceService,
    ) {}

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
                'name' => 'list_invoices',
                'description' => 'Baca SEMUA daftar invoice secara lengkap: mencakup Invoice Project Keetech (/admin/project-invoices, kode INV-KTC-...), Invoice Toko KeeHub (kode INV-...), dan Invoice Servis IT (INV-SVC-...), beserta ringkasan total tagihan, sudah dibayar, dan sisa tagihan.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'source' => [
                            'type' => 'string',
                            'enum' => ['all', 'project', 'store', 'service'],
                            'description' => 'Sumber invoice: "all" (semua termasuk project-invoices), "project" (khusus Invoice Project Keetech), "store" (khusus toko/order), atau "service". Default: "all".',
                        ],
                        'status' => [
                            'type' => 'string',
                            'enum' => ['draft', 'unpaid', 'partial', 'paid', 'cancelled', 'void', 'refunded'],
                            'description' => 'Filter status pembayaran invoice.',
                        ],
                        'project_type' => [
                            'type' => 'string',
                            'enum' => array_keys(ProjectInvoice::PROJECT_TYPES),
                            'description' => 'Filter kategori project khusus untuk project invoice.',
                        ],
                        'q' => [
                            'type' => 'string',
                            'description' => 'Kata kunci pencarian: nomor invoice, nama klien, perusahaan, nama project, atau WhatsApp.',
                        ],
                        'per_page' => [
                            'type' => 'integer',
                            'description' => 'Jumlah hasil maksimal per halaman (1-100, default 25).',
                        ],
                        'page' => [
                            'type' => 'integer',
                            'description' => 'Nomor halaman (default 1).',
                        ],
                    ],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'get_invoice_status',
                'description' => 'Cek detail & status pembayaran invoice (mendukung Invoice Project Keetech INV-KTC-..., Invoice Toko INV-..., maupun Servis INV-SVC-...), sisa tagihan, dan link PDF. Jika tanpa invoice_id/code, akan menampilkan semua invoice gabungan sesuai filter.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'invoice_id' => [
                            'type' => ['integer', 'string'],
                            'description' => 'ID numerik atau kode invoice (contoh: "INV-KTC-20261209-0001" atau "INV-20261209-0001").',
                        ],
                        'code' => [
                            'type' => 'string',
                            'description' => 'Kode invoice (contoh: "INV-KTC-20261209-0001" atau "INV-20261209-0001").',
                        ],
                        'invoice_type' => [
                            'type' => 'string',
                            'enum' => ['project', 'store', 'service'],
                            'description' => 'Tipe invoice jika mencari dengan ID numerik.',
                        ],
                        'source' => [
                            'type' => 'string',
                            'enum' => ['all', 'project', 'store', 'service'],
                            'description' => 'Sumber invoice saat mencari daftar (default: "all").',
                        ],
                        'status' => [
                            'type' => 'string',
                            'enum' => ['draft', 'unpaid', 'partial', 'paid', 'cancelled', 'void', 'refunded'],
                            'description' => 'Filter status pembayaran jika mencari daftar invoice.',
                        ],
                        'q' => [
                            'type' => 'string',
                            'description' => 'Cari berdasarkan nama klien/customer, perusahaan, project, atau kode invoice.',
                        ],
                    ],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'create_invoice',
                'description' => 'Buat invoice baru: bisa Invoice Toko KeeHub (INV-..., kurangi stok produk) ATAU Invoice Project Keetech (/admin/project-invoices, INV-KTC-... jika invoice_type="project" atau project_name diisi).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'invoice_type' => [
                            'type' => 'string',
                            'enum' => ['store', 'project'],
                            'description' => 'Pilih "project" untuk Invoice Project Keetech (/admin/project-invoices) atau "store" untuk Invoice Toko/Order.',
                        ],
                        'order_id' => [
                            'type' => 'integer',
                            'description' => 'ID pesanan toko yang sudah ada (khusus invoice_type="store").',
                        ],
                        'project_name' => [
                            'type' => 'string',
                            'description' => 'Nama project aplikasi/website (wajib jika invoice_type="project").',
                        ],
                        'project_type' => [
                            'type' => 'string',
                            'enum' => array_keys(ProjectInvoice::PROJECT_TYPES),
                            'description' => 'Kategori layanan project (website, web_app, mobile_app, system, ecommerce, maintenance, consulting, other).',
                        ],
                        'payment_term' => [
                            'type' => 'string',
                            'enum' => array_keys(ProjectInvoice::PAYMENT_TERMS),
                            'description' => 'Termin project (full, dp, termin_2, pelunasan, monthly, custom).',
                        ],
                        'payment_term_label' => [
                            'type' => 'string',
                            'description' => 'Label termin khusus (contoh: "DP 50% di awal").',
                        ],
                        'customer_id' => [
                            'type' => 'integer',
                            'description' => 'ID customer terdaftar (opsional).',
                        ],
                        'customer_name' => [
                            'type' => 'string',
                            'description' => 'Nama customer untuk invoice toko.',
                        ],
                        'customer_whatsapp' => [
                            'type' => 'string',
                            'description' => 'Nomor WhatsApp customer untuk invoice toko.',
                        ],
                        'client_name' => [
                            'type' => 'string',
                            'description' => 'Nama klien / PIC untuk project invoice.',
                        ],
                        'client_company' => [
                            'type' => 'string',
                            'description' => 'Nama perusahaan / instansi klien untuk project invoice.',
                        ],
                        'client_phone' => [
                            'type' => 'string',
                            'description' => 'Nomor WhatsApp / telepon klien project.',
                        ],
                        'client_email' => [
                            'type' => 'string',
                        ],
                        'client_address' => [
                            'type' => 'string',
                        ],
                        'items' => [
                            'type' => 'array',
                            'description' => 'Daftar item produk, modul fitur, atau jasa.',
                            'items' => [
                                'type' => 'object',
                                'properties' => [
                                    'product_id' => ['type' => 'integer'],
                                    'item_type' => [
                                        'type' => 'string',
                                        'enum' => ['product', 'build', 'service', 'labor', 'customer_owned'],
                                    ],
                                    'item_name' => ['type' => 'string'],
                                    'name' => ['type' => 'string'],
                                    'description' => ['type' => 'string'],
                                    'quantity' => ['type' => 'integer', 'minimum' => 1],
                                    'unit' => ['type' => 'string'],
                                    'price' => ['type' => 'integer'],
                                ],
                            ],
                        ],
                        'discount' => ['type' => 'integer'],
                        'tax' => ['type' => 'integer'],
                        'shipping' => ['type' => 'integer'],
                        'paid_amount' => ['type' => 'integer'],
                        'status' => [
                            'type' => 'string',
                            'enum' => ['draft', 'unpaid', 'partial', 'paid', 'cancelled'],
                        ],
                        'invoice_date' => ['type' => 'string', 'description' => 'Format YYYY-MM-DD'],
                        'due_date' => ['type' => 'string', 'description' => 'Format YYYY-MM-DD'],
                        'notes' => ['type' => 'string'],
                        'terms' => ['type' => 'string'],
                        'deduct_stock' => ['type' => 'boolean'],
                    ],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'create_project_invoice',
                'description' => 'Buat Invoice Project (KEETECH IT SOLUTION) baru di halaman /admin/project-invoices (kode INV-KTC-...) lengkap dengan rincian scope pekerjaan, termin, dan link PDF.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'project_name' => [
                            'type' => 'string',
                            'description' => 'Nama project / layanan IT (contoh: "Pengembangan Website Profil & POS").',
                        ],
                        'project_type' => [
                            'type' => 'string',
                            'enum' => array_keys(ProjectInvoice::PROJECT_TYPES),
                            'description' => 'Kategori project (default: "website").',
                        ],
                        'client_name' => [
                            'type' => 'string',
                            'description' => 'Nama klien / PIC (contoh: "Bpk. Budi Santoso").',
                        ],
                        'client_company' => [
                            'type' => 'string',
                            'description' => 'Nama perusahaan / instansi klien (opsional).',
                        ],
                        'client_phone' => [
                            'type' => 'string',
                            'description' => 'Nomor WhatsApp / HP klien.',
                        ],
                        'client_email' => [
                            'type' => 'string',
                            'description' => 'Email klien.',
                        ],
                        'client_address' => [
                            'type' => 'string',
                            'description' => 'Alamat klien / kantor.',
                        ],
                        'customer_id' => [
                            'type' => 'integer',
                            'description' => 'ID customer terdaftar (opsional).',
                        ],
                        'payment_term' => [
                            'type' => 'string',
                            'enum' => array_keys(ProjectInvoice::PAYMENT_TERMS),
                            'description' => 'Tahapan termin pembayaran (full, dp, termin_2, pelunasan, monthly, custom).',
                        ],
                        'payment_term_label' => [
                            'type' => 'string',
                            'description' => 'Keterangan termin khusus (contoh: "DP 50% sebelum pengerjaan").',
                        ],
                        'invoice_date' => [
                            'type' => 'string',
                            'description' => 'Tanggal invoice YYYY-MM-DD (default hari ini).',
                        ],
                        'due_date' => [
                            'type' => 'string',
                            'description' => 'Tanggal jatuh tempo YYYY-MM-DD (default +14 hari).',
                        ],
                        'discount' => [
                            'type' => 'integer',
                            'description' => 'Potongan diskon dalam Rupiah (default 0).',
                        ],
                        'tax' => [
                            'type' => 'integer',
                            'description' => 'PPN / pajak dalam Rupiah (default 0).',
                        ],
                        'paid_amount' => [
                            'type' => 'integer',
                            'description' => 'Nominal yang sudah dibayar / DP masuk dalam Rupiah (default 0).',
                        ],
                        'status' => [
                            'type' => 'string',
                            'enum' => array_keys(ProjectInvoice::STATUSES),
                            'description' => 'Status pembayaran (draft, unpaid, partial, paid, cancelled).',
                        ],
                        'notes' => [
                            'type' => 'string',
                            'description' => 'Catatan tambahan / SLA garansi.',
                        ],
                        'terms' => [
                            'type' => 'string',
                            'description' => 'Syarat & ketentuan project (otomatis terisi default Keetech jika dikosongkan).',
                        ],
                        'items' => [
                            'type' => 'array',
                            'description' => 'Daftar modul / pekerjaan yang ditagihkan.',
                            'items' => [
                                'type' => 'object',
                                'properties' => [
                                    'item_name' => [
                                        'type' => 'string',
                                        'description' => 'Nama modul / fitur / jasa.',
                                    ],
                                    'description' => [
                                        'type' => 'string',
                                        'description' => 'Rincian ruang lingkup pekerjaan (opsional).',
                                    ],
                                    'quantity' => [
                                        'type' => 'integer',
                                        'minimum' => 1,
                                    ],
                                    'unit' => [
                                        'type' => 'string',
                                        'description' => 'Satuan (contoh: Paket, Modul, Bulan, Unit). Default: Paket.',
                                    ],
                                    'price' => [
                                        'type' => 'integer',
                                        'description' => 'Harga satuan dalam Rupiah.',
                                    ],
                                ],
                                'required' => ['item_name', 'price'],
                            ],
                        ],
                    ],
                    'required' => ['project_name', 'client_name', 'items'],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'update_invoice_status',
                'description' => 'Ubah status pembayaran invoice (baik Invoice Project Keetech INV-KTC-... maupun Invoice Toko INV-...) menjadi paid (Lunas), partial (DP/Sebagian), unpaid, draft, cancelled, atau void.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'invoice_id' => [
                            'type' => ['integer', 'string'],
                            'description' => 'Kode invoice (contoh: "INV-KTC-20261209-0001" atau "INV-20261209-0001") atau ID numerik.',
                        ],
                        'invoice_type' => [
                            'type' => 'string',
                            'enum' => ['project', 'store'],
                            'description' => 'Tipe invoice jika mengirim ID numerik (otomatis terdeteksi jika memakai kode INV-KTC-... atau INV-...).',
                        ],
                        'status' => [
                            'type' => 'string',
                            'enum' => ['draft', 'unpaid', 'partial', 'paid', 'cancelled', 'void', 'refunded'],
                            'description' => 'Status baru untuk invoice.',
                        ],
                        'paid_amount' => [
                            'type' => 'integer',
                            'description' => 'Total nominal yang sudah dibayar (otomatis diset penuh = total jika status="paid" dan dikosongkan).',
                        ],
                        'payment_method' => [
                            'type' => 'string',
                            'enum' => Payment::METHODS,
                            'description' => 'Metode pembayaran untuk pencatatan payment invoice toko (default: transfer).',
                        ],
                        'payment_reference' => [
                            'type' => 'string',
                            'description' => 'Nomor referensi bukti transfer (opsional).',
                        ],
                        'notes' => [
                            'type' => 'string',
                            'description' => 'Catatan perubahan status.',
                        ],
                    ],
                    'required' => ['invoice_id', 'status'],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'update_invoice',
                'description' => 'Edit / update data lengkap invoice beserta daftar item (mendukung Invoice Project Keetech INV-KTC-... dan Invoice Toko INV-...), serta hitung ulang total otomatis.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'invoice_id' => [
                            'type' => ['integer', 'string'],
                            'description' => 'Kode invoice (INV-KTC-... atau INV-...) atau ID numerik.',
                        ],
                        'invoice_type' => [
                            'type' => 'string',
                            'enum' => ['project', 'store'],
                            'description' => 'Tipe invoice jika menggunakan ID numerik.',
                        ],
                        'project_name' => ['type' => 'string'],
                        'project_type' => [
                            'type' => 'string',
                            'enum' => array_keys(ProjectInvoice::PROJECT_TYPES),
                        ],
                        'client_name' => ['type' => 'string'],
                        'client_company' => ['type' => 'string'],
                        'client_phone' => ['type' => 'string'],
                        'client_email' => ['type' => 'string'],
                        'client_address' => ['type' => 'string'],
                        'payment_term' => [
                            'type' => 'string',
                            'enum' => array_keys(ProjectInvoice::PAYMENT_TERMS),
                        ],
                        'payment_term_label' => ['type' => 'string'],
                        'invoice_date' => ['type' => 'string'],
                        'due_date' => ['type' => 'string'],
                        'discount' => ['type' => 'integer'],
                        'tax' => ['type' => 'integer'],
                        'shipping' => ['type' => 'integer'],
                        'paid_amount' => ['type' => 'integer'],
                        'status' => [
                            'type' => 'string',
                            'enum' => ['draft', 'unpaid', 'partial', 'paid', 'cancelled', 'void', 'refunded'],
                        ],
                        'notes' => ['type' => 'string'],
                        'terms' => ['type' => 'string'],
                        'items' => [
                            'type' => 'array',
                            'description' => 'Jika dikirim, daftar item invoice akan diganti dengan daftar item baru ini dan total dihitung ulang.',
                            'items' => [
                                'type' => 'object',
                                'properties' => [
                                    'product_id' => ['type' => 'integer'],
                                    'item_type' => ['type' => 'string'],
                                    'item_name' => ['type' => 'string'],
                                    'name' => ['type' => 'string'],
                                    'description' => ['type' => 'string'],
                                    'quantity' => ['type' => 'integer', 'minimum' => 1],
                                    'unit' => ['type' => 'string'],
                                    'price' => ['type' => 'integer'],
                                ],
                            ],
                        ],
                    ],
                    'required' => ['invoice_id'],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'delete_invoice',
                'description' => 'Hapus invoice (mendukung Invoice Project Keetech INV-KTC-... maupun Invoice Toko INV-...).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'invoice_id' => [
                            'type' => ['integer', 'string'],
                            'description' => 'Kode invoice (INV-KTC-... atau INV-...) atau ID numerik.',
                        ],
                        'invoice_type' => [
                            'type' => 'string',
                            'enum' => ['project', 'store'],
                            'description' => 'Tipe invoice jika menggunakan ID numerik.',
                        ],
                        'cancel_order' => [
                            'type' => 'boolean',
                            'description' => 'Khusus invoice toko: batalkan order terkait & kembalikan stok (default: true).',
                        ],
                    ],
                    'required' => ['invoice_id'],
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
            'list_invoices' => $this->handleListInvoices($arguments),
            'get_invoice_status' => $this->handleGetInvoiceStatus($arguments),
            'create_invoice' => $this->handleCreateInvoice($arguments),
            'create_project_invoice' => $this->handleCreateProjectInvoice($arguments),
            'update_invoice_status' => $this->handleUpdateInvoiceStatus($arguments),
            'update_invoice' => $this->handleUpdateInvoice($arguments),
            'delete_invoice' => $this->handleDeleteInvoice($arguments),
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
    private function handleListInvoices(array $arguments): array
    {
        $result = $this->invoiceService->listUnifiedInvoices($arguments);

        return [
            'invoices' => $result['items'],
            'summary' => $result['summary'],
            'total' => $result['pagination']['total'],
            'current_page' => $result['pagination']['current_page'],
            'per_page' => $result['pagination']['per_page'],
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
            return [
                'invoice' => $this->invoiceService->findAnyInvoiceFormatted(
                    $identifier,
                    $arguments['invoice_type'] ?? $arguments['source'] ?? null
                ),
            ];
        }

        return $this->handleListInvoices($arguments);
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function handleCreateInvoice(array $arguments): array
    {
        $isProject = $this->invoiceService->isProjectTarget(
            null,
            $arguments['invoice_type'] ?? (! empty($arguments['project_name']) ? 'project' : null)
        );

        if ($isProject) {
            $projectInvoice = $this->invoiceService->createProjectInvoice($arguments);

            return [
                'invoice' => $this->invoiceService->formatProjectInvoice($projectInvoice),
            ];
        }

        $invoice = $this->agentApi->createInvoice($arguments);

        return [
            'invoice' => $this->invoiceService->formatStoreInvoiceUnified($invoice),
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function handleCreateProjectInvoice(array $arguments): array
    {
        $projectInvoice = $this->invoiceService->createProjectInvoice($arguments);

        return [
            'invoice' => $this->invoiceService->formatProjectInvoice($projectInvoice),
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function handleUpdateInvoiceStatus(array $arguments): array
    {
        $identifier = $arguments['invoice_id'] ?? $arguments['code'] ?? null;
        if ($identifier === null || trim((string) $identifier) === '') {
            throw new \DomainException('Parameter invoice_id wajib diisi.');
        }

        $explicitType = $arguments['invoice_type'] ?? null;

        if ($this->invoiceService->isProjectTarget($identifier, $explicitType)) {
            $updated = $this->invoiceService->updateProjectInvoiceStatus($identifier, $arguments);

            return [
                'invoice' => $this->invoiceService->formatProjectInvoice($updated),
            ];
        }

        $updated = $this->invoiceService->updateStoreInvoiceStatus($identifier, $arguments);

        return [
            'invoice' => $this->invoiceService->formatStoreInvoiceUnified($updated),
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function handleUpdateInvoice(array $arguments): array
    {
        $identifier = $arguments['invoice_id'] ?? $arguments['code'] ?? null;
        if ($identifier === null || trim((string) $identifier) === '') {
            throw new \DomainException('Parameter invoice_id wajib diisi.');
        }

        $explicitType = $arguments['invoice_type'] ?? null;
        $payload = collect($arguments)->except(['invoice_id', 'code', 'invoice_type'])->all();

        if ($this->invoiceService->isProjectTarget($identifier, $explicitType)) {
            $updated = $this->invoiceService->updateProjectInvoice($identifier, $payload);

            return [
                'invoice' => $this->invoiceService->formatProjectInvoice($updated),
            ];
        }

        $updated = $this->invoiceService->updateStoreInvoice($identifier, $payload);

        return [
            'invoice' => $this->invoiceService->formatStoreInvoiceUnified($updated),
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function handleDeleteInvoice(array $arguments): array
    {
        $identifier = $arguments['invoice_id'] ?? $arguments['code'] ?? null;
        if ($identifier === null || trim((string) $identifier) === '') {
            throw new \DomainException('Parameter invoice_id wajib diisi.');
        }

        $explicitType = $arguments['invoice_type'] ?? null;

        if ($this->invoiceService->isProjectTarget($identifier, $explicitType)) {
            return [
                'deleted' => $this->invoiceService->deleteProjectInvoice($identifier),
            ];
        }

        $cancelOrder = array_key_exists('cancel_order', $arguments)
            ? (bool) $arguments['cancel_order']
            : true;

        return [
            'deleted' => $this->invoiceService->deleteStoreInvoice($identifier, $cancelOrder),
        ];
    }
}
