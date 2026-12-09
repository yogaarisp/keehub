<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProjectInvoice;
use App\Models\Service;
use InvalidArgumentException;

class AgentMcpService
{
    public const SERVER_NAME = 'keehub-mcp-server';

    public const SERVER_VERSION = '1.2.0';

    /** @var array<int, string> */
    public const SUPPORTED_PROTOCOL_VERSIONS = [
        '2025-03-26',
        '2024-11-05',
    ];

    public function __construct(
        private readonly AgentApiService $agentApi,
        private readonly AgentInvoiceService $invoiceService,
        private readonly AgentCrudService $crudService,
    ) {}

    /**
     * Return all MCP tool definitions with JSON Schema input specifications.
     *
     * @return array<int, array<string, mixed>>
     */
    public function toolDefinitions(): array
    {
        return [
            // =================================================================
            // PRODUCTS & STOCK (CRUD + STOCK ADJUSTMENT)
            // =================================================================
            [
                'name' => 'search_products_stock',
                'description' => 'Cari produk KeeHub berdasarkan nama/SKU/kategori serta tampilkan harga jual dan stok terkini.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'q' => ['type' => 'string', 'description' => 'Kata kunci nama produk, SKU, atau varian.'],
                        'category' => ['type' => 'string', 'description' => 'ID, slug, atau nama kategori produk.'],
                        'low_stock' => ['type' => 'boolean', 'description' => 'Filter hanya barang dengan stok menipis/habis.'],
                        'include_inactive' => ['type' => 'boolean', 'description' => 'Sertakan produk nonaktif.'],
                        'per_page' => ['type' => 'integer', 'description' => 'Jumlah hasil maksimal (1-100, default 20).'],
                    ],
                ],
            ],
            [
                'name' => 'get_low_stock_alerts',
                'description' => 'Ambil daftar peringatan barang yang stoknya menipis atau habis (current_stock <= min_stock).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'limit' => ['type' => 'integer', 'description' => 'Batas jumlah produk (1-100, default 50).'],
                    ],
                ],
            ],
            [
                'name' => 'create_product',
                'description' => 'Tambah produk baru ke katalog KeeHub beserta stok awal.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'name' => ['type' => 'string', 'description' => 'Nama produk.'],
                        'sku' => ['type' => 'string', 'description' => 'SKU produk (otomatis dibuat jika dikosongkan).'],
                        'category_id' => ['type' => 'integer'],
                        'category_name' => ['type' => 'string', 'description' => 'Nama kategori (otomatis dicari/dibuat jika category_id kosong).'],
                        'brand_id' => ['type' => 'integer'],
                        'brand_name' => ['type' => 'string'],
                        'price' => ['type' => 'integer', 'description' => 'Harga jual dalam Rupiah.'],
                        'cost_price' => ['type' => 'integer', 'description' => 'Harga modal dalam Rupiah.'],
                        'initial_stock' => ['type' => 'integer', 'description' => 'Jumlah stok awal (default 0).'],
                        'min_stock' => ['type' => 'integer', 'description' => 'Batas minimum peringatan stok (default 2).'],
                        'warranty' => ['type' => 'string'],
                        'description' => ['type' => 'string'],
                        'is_active' => ['type' => 'boolean'],
                    ],
                    'required' => ['name', 'price'],
                ],
            ],
            [
                'name' => 'update_product',
                'description' => 'Edit data produk (nama, harga, modal, status aktif, kategori, maupun stok).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'product_id' => ['type' => ['integer', 'string'], 'description' => 'ID produk atau SKU.'],
                        'sku' => ['type' => 'string'],
                        'name' => ['type' => 'string'],
                        'category_id' => ['type' => 'integer'],
                        'category_name' => ['type' => 'string'],
                        'brand_name' => ['type' => 'string'],
                        'price' => ['type' => 'integer'],
                        'cost_price' => ['type' => 'integer'],
                        'current_stock' => ['type' => 'integer', 'description' => 'Set jumlah stok langsung ke angka ini.'],
                        'min_stock' => ['type' => 'integer'],
                        'warranty' => ['type' => 'string'],
                        'description' => ['type' => 'string'],
                        'is_active' => ['type' => 'boolean'],
                    ],
                ],
            ],
            [
                'name' => 'update_product_stock',
                'description' => 'Tambah, kurangi, atau set ulang jumlah stok produk beserta pencatatan mutasi stok.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'product_id' => ['type' => ['integer', 'string'], 'description' => 'ID produk atau SKU.'],
                        'sku' => ['type' => 'string'],
                        'action' => [
                            'type' => 'string',
                            'enum' => ['in', 'out', 'set', 'adjustment'],
                            'description' => '"in" (tambah stok masuk), "out" (kurangi stok keluar), "set" (set stok menjadi angka pasti).',
                        ],
                        'quantity' => ['type' => 'integer', 'description' => 'Jumlah perubahan atau target stok.'],
                        'min_stock' => ['type' => 'integer'],
                        'notes' => ['type' => 'string', 'description' => 'Catatan mutasi stok.'],
                    ],
                    'required' => ['quantity'],
                ],
            ],
            [
                'name' => 'delete_product',
                'description' => 'Hapus produk dari katalog berdasarkan ID atau SKU.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'product_id' => ['type' => ['integer', 'string'], 'description' => 'ID produk atau SKU.'],
                        'sku' => ['type' => 'string'],
                    ],
                ],
            ],

            // =================================================================
            // CUSTOMERS (FULL CRUD)
            // =================================================================
            [
                'name' => 'list_customers',
                'description' => 'Cari dan lihat daftar pelanggan/klien terdaftar.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'q' => ['type' => 'string', 'description' => 'Cari nama, nomor WhatsApp, atau email.'],
                        'per_page' => ['type' => 'integer'],
                    ],
                ],
            ],
            [
                'name' => 'create_customer',
                'description' => 'Tambah kontak pelanggan/klien baru.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'name' => ['type' => 'string'],
                        'whatsapp' => ['type' => 'string'],
                        'email' => ['type' => 'string'],
                        'notes' => ['type' => 'string'],
                    ],
                    'required' => ['name'],
                ],
            ],
            [
                'name' => 'update_customer',
                'description' => 'Edit data kontak pelanggan/klien.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'customer_id' => ['type' => 'integer'],
                        'name' => ['type' => 'string'],
                        'whatsapp' => ['type' => 'string'],
                        'email' => ['type' => 'string'],
                        'notes' => ['type' => 'string'],
                    ],
                    'required' => ['customer_id'],
                ],
            ],
            [
                'name' => 'delete_customer',
                'description' => 'Hapus data pelanggan berdasarkan customer_id.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'customer_id' => ['type' => 'integer'],
                    ],
                    'required' => ['customer_id'],
                ],
            ],

            // =================================================================
            // ORDERS (FULL CRUD + STATUS)
            // =================================================================
            [
                'name' => 'list_orders',
                'description' => 'Lihat daftar pesanan terbaru beserta data customer, item, dan ringkasan invoice.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'status' => ['type' => 'string', 'enum' => Order::STATUSES],
                        'q' => ['type' => 'string', 'description' => 'Cari kode order (ORD-...), nama customer, atau WhatsApp.'],
                        'per_page' => ['type' => 'integer'],
                    ],
                ],
            ],
            [
                'name' => 'get_order_detail',
                'description' => 'Ambil detail lengkap satu pesanan beserta item, riwayat status, dan status invoice.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'order_id' => ['type' => ['integer', 'string'], 'description' => 'ID numerik atau kode ORD-...'],
                        'code' => ['type' => 'string'],
                    ],
                ],
            ],
            [
                'name' => 'create_order',
                'description' => 'Buat pesanan toko baru beserta validasi stok.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'customer_id' => ['type' => 'integer'],
                        'customer_name' => ['type' => 'string'],
                        'customer_whatsapp' => ['type' => 'string'],
                        'channel' => ['type' => 'string', 'enum' => Order::CHANNELS],
                        'discount' => ['type' => 'integer'],
                        'shipping_cost' => ['type' => 'integer'],
                        'shipping_name' => ['type' => 'string'],
                        'shipping_phone' => ['type' => 'string'],
                        'shipping_address' => ['type' => 'string'],
                        'notes' => ['type' => 'string'],
                        'confirm' => ['type' => 'boolean', 'description' => 'Langsung konfirmasi order & kurangi stok.'],
                        'items' => [
                            'type' => 'array',
                            'items' => [
                                'type' => 'object',
                                'properties' => [
                                    'product_id' => ['type' => 'integer'],
                                    'item_type' => ['type' => 'string'],
                                    'name' => ['type' => 'string'],
                                    'quantity' => ['type' => 'integer', 'minimum' => 1],
                                    'price' => ['type' => 'integer'],
                                ],
                                'required' => ['quantity'],
                            ],
                        ],
                    ],
                    'required' => ['items'],
                ],
            ],
            [
                'name' => 'update_order',
                'description' => 'Edit data pesanan (alamat, ongkir, diskon, catatan, status, maupun daftar item) dan hitung ulang total otomatis.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'order_id' => ['type' => ['integer', 'string'], 'description' => 'ID numerik atau kode ORD-...'],
                        'code' => ['type' => 'string'],
                        'customer_id' => ['type' => 'integer'],
                        'status' => ['type' => 'string'],
                        'discount' => ['type' => 'integer'],
                        'shipping_cost' => ['type' => 'integer'],
                        'shipping_name' => ['type' => 'string'],
                        'shipping_phone' => ['type' => 'string'],
                        'shipping_address' => ['type' => 'string'],
                        'notes' => ['type' => 'string'],
                        'items' => ['type' => 'array'],
                    ],
                ],
            ],
            [
                'name' => 'update_order_status',
                'description' => 'Ubah status pesanan (pending, confirmed, processing, ready, shipped, completed, cancelled) dengan pengelolaan stok otomatis.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'order_id' => ['type' => ['integer', 'string'], 'description' => 'ID numerik atau kode ORD-...'],
                        'code' => ['type' => 'string'],
                        'status' => [
                            'type' => 'string',
                            'description' => 'Status baru: pending, confirmed, processing, ready, shipped, completed, atau cancelled.',
                        ],
                        'notes' => ['type' => 'string'],
                    ],
                    'required' => ['status'],
                ],
            ],
            [
                'name' => 'delete_order',
                'description' => 'Hapus pesanan dan kembalikan stok yang sudah terpotong secara otomatis.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'order_id' => ['type' => ['integer', 'string'], 'description' => 'ID numerik atau kode ORD-...'],
                        'code' => ['type' => 'string'],
                    ],
                ],
            ],

            // =================================================================
            // INVOICES & KEETECH PROJECT INVOICES (UNIFIED READ + FULL CRUD)
            // =================================================================
            [
                'name' => 'list_invoices',
                'description' => 'Baca SEMUA daftar invoice secara lengkap: mencakup Invoice Project Keetech (/admin/project-invoices, kode INV-KTC-...), Invoice Toko KeeHub (INV-...), dan Invoice Servis IT (INV-SVC-...), beserta ringkasan piutang.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'source' => [
                            'type' => 'string',
                            'enum' => ['all', 'project', 'store', 'service'],
                            'description' => 'Default: "all" (menampilkan semua termasuk project-invoices).',
                        ],
                        'status' => ['type' => 'string'],
                        'project_type' => ['type' => 'string', 'enum' => array_keys(ProjectInvoice::PROJECT_TYPES)],
                        'q' => ['type' => 'string'],
                        'per_page' => ['type' => 'integer'],
                        'page' => ['type' => 'integer'],
                    ],
                ],
            ],
            [
                'name' => 'get_invoice_status',
                'description' => 'Cek detail & status pembayaran invoice (INV-KTC-..., INV-..., maupun INV-SVC-...), sisa tagihan, dan link PDF.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'invoice_id' => ['type' => ['integer', 'string']],
                        'code' => ['type' => 'string'],
                        'invoice_type' => ['type' => 'string', 'enum' => ['project', 'store', 'service']],
                        'source' => ['type' => 'string', 'enum' => ['all', 'project', 'store', 'service']],
                        'status' => ['type' => 'string'],
                        'q' => ['type' => 'string'],
                    ],
                ],
            ],
            [
                'name' => 'create_invoice',
                'description' => 'Buat invoice baru: bisa Invoice Toko KeeHub (INV-..., kurangi stok) ATAU Invoice Project Keetech (/admin/project-invoices, INV-KTC-... jika invoice_type="project" atau project_name diisi).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'invoice_type' => ['type' => 'string', 'enum' => ['store', 'project']],
                        'order_id' => ['type' => 'integer'],
                        'project_name' => ['type' => 'string'],
                        'project_type' => ['type' => 'string', 'enum' => array_keys(ProjectInvoice::PROJECT_TYPES)],
                        'payment_term' => ['type' => 'string', 'enum' => array_keys(ProjectInvoice::PAYMENT_TERMS)],
                        'payment_term_label' => ['type' => 'string'],
                        'customer_id' => ['type' => 'integer'],
                        'customer_name' => ['type' => 'string'],
                        'customer_whatsapp' => ['type' => 'string'],
                        'client_name' => ['type' => 'string'],
                        'client_company' => ['type' => 'string'],
                        'client_phone' => ['type' => 'string'],
                        'client_email' => ['type' => 'string'],
                        'client_address' => ['type' => 'string'],
                        'items' => ['type' => 'array'],
                        'discount' => ['type' => 'integer'],
                        'tax' => ['type' => 'integer'],
                        'shipping' => ['type' => 'integer'],
                        'paid_amount' => ['type' => 'integer'],
                        'status' => ['type' => 'string'],
                        'invoice_date' => ['type' => 'string'],
                        'due_date' => ['type' => 'string'],
                        'notes' => ['type' => 'string'],
                        'terms' => ['type' => 'string'],
                        'deduct_stock' => ['type' => 'boolean'],
                    ],
                ],
            ],
            [
                'name' => 'create_project_invoice',
                'description' => 'Buat Invoice Project (KEETECH IT SOLUTION) baru di /admin/project-invoices (kode INV-KTC-...) lengkap dengan scope pekerjaan, termin, dan link PDF.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'project_name' => ['type' => 'string'],
                        'project_type' => ['type' => 'string', 'enum' => array_keys(ProjectInvoice::PROJECT_TYPES)],
                        'client_name' => ['type' => 'string'],
                        'client_company' => ['type' => 'string'],
                        'client_phone' => ['type' => 'string'],
                        'client_email' => ['type' => 'string'],
                        'client_address' => ['type' => 'string'],
                        'customer_id' => ['type' => 'integer'],
                        'payment_term' => ['type' => 'string', 'enum' => array_keys(ProjectInvoice::PAYMENT_TERMS)],
                        'payment_term_label' => ['type' => 'string'],
                        'invoice_date' => ['type' => 'string'],
                        'due_date' => ['type' => 'string'],
                        'discount' => ['type' => 'integer'],
                        'tax' => ['type' => 'integer'],
                        'paid_amount' => ['type' => 'integer'],
                        'status' => ['type' => 'string'],
                        'notes' => ['type' => 'string'],
                        'terms' => ['type' => 'string'],
                        'items' => [
                            'type' => 'array',
                            'items' => [
                                'type' => 'object',
                                'properties' => [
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
                    'required' => ['project_name', 'client_name', 'items'],
                ],
            ],
            [
                'name' => 'update_invoice_status',
                'description' => 'Ubah status pembayaran invoice apa pun (INV-KTC-..., INV-..., maupun INV-SVC-...) menjadi paid/lunas, partial/dp, unpaid/belum lunas, draft, cancelled/batal, atau void.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'invoice_id' => ['type' => ['integer', 'string'], 'description' => 'Kode invoice (INV-KTC-..., INV-..., INV-SVC-...) atau ID numerik.'],
                        'code' => ['type' => 'string', 'description' => 'Alias kode invoice.'],
                        'invoice_type' => ['type' => 'string', 'enum' => ['project', 'store', 'service']],
                        'status' => [
                            'type' => 'string',
                            'description' => 'Status baru: paid (lunas), partial (DP), unpaid (belum lunas), draft, cancelled (batal), void, atau refunded.',
                        ],
                        'paid_amount' => ['type' => 'integer', 'description' => 'Total nominal yang sudah dibayar.'],
                        'payment_method' => ['type' => 'string', 'enum' => Payment::METHODS],
                        'payment_reference' => ['type' => 'string'],
                        'notes' => ['type' => 'string'],
                    ],
                    'required' => ['status'],
                ],
            ],
            [
                'name' => 'update_invoice',
                'description' => 'Edit / revisi data invoice beserta daftar item (mendukung INV-KTC-..., INV-..., dan INV-SVC-...) serta hitung ulang total otomatis.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'invoice_id' => ['type' => ['integer', 'string'], 'description' => 'Kode invoice atau ID numerik.'],
                        'code' => ['type' => 'string'],
                        'invoice_type' => ['type' => 'string', 'enum' => ['project', 'store', 'service']],
                        'project_name' => ['type' => 'string'],
                        'project_type' => ['type' => 'string'],
                        'client_name' => ['type' => 'string'],
                        'client_company' => ['type' => 'string'],
                        'client_phone' => ['type' => 'string'],
                        'client_email' => ['type' => 'string'],
                        'client_address' => ['type' => 'string'],
                        'payment_term' => ['type' => 'string'],
                        'payment_term_label' => ['type' => 'string'],
                        'invoice_date' => ['type' => 'string'],
                        'due_date' => ['type' => 'string'],
                        'discount' => ['type' => 'integer'],
                        'tax' => ['type' => 'integer'],
                        'shipping' => ['type' => 'integer'],
                        'paid_amount' => ['type' => 'integer'],
                        'status' => ['type' => 'string'],
                        'notes' => ['type' => 'string'],
                        'terms' => ['type' => 'string'],
                        'items' => ['type' => 'array'],
                    ],
                ],
            ],
            [
                'name' => 'delete_invoice',
                'description' => 'Hapus invoice (mendukung INV-KTC-..., INV-..., maupun INV-SVC-...).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'invoice_id' => ['type' => ['integer', 'string'], 'description' => 'Kode invoice atau ID numerik.'],
                        'code' => ['type' => 'string'],
                        'invoice_type' => ['type' => 'string', 'enum' => ['project', 'store', 'service']],
                        'cancel_order' => ['type' => 'boolean'],
                    ],
                ],
            ],

            // =================================================================
            // IT SERVICES (/admin/services — FULL CRUD + STATUS)
            // =================================================================
            [
                'name' => 'list_services',
                'description' => 'Lihat daftar tiket servis IT (/admin/services, kode SVC-... / INV-SVC-...).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'status' => ['type' => 'string'],
                        'q' => ['type' => 'string', 'description' => 'Cari kode SVC-..., INV-SVC-..., perangkat, atau nama pelanggan.'],
                        'per_page' => ['type' => 'integer'],
                    ],
                ],
            ],
            [
                'name' => 'create_service',
                'description' => 'Buat tiket servis IT baru (/admin/services) beserta estimasi biaya dan daftar item jasa/sparepart.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'customer_id' => ['type' => 'integer'],
                        'customer_name' => ['type' => 'string'],
                        'customer_whatsapp' => ['type' => 'string'],
                        'company_name' => ['type' => 'string'],
                        'service_type' => ['type' => 'string'],
                        'device_name' => ['type' => 'string', 'description' => 'Nama perangkat (contoh: "Laptop Asus ROG G14").'],
                        'serial_number' => ['type' => 'string'],
                        'device_specs' => ['type' => 'string'],
                        'completeness' => ['type' => 'string'],
                        'problem_description' => ['type' => 'string'],
                        'diagnosis' => ['type' => 'string'],
                        'estimated_cost' => ['type' => 'integer'],
                        'status' => ['type' => 'string', 'enum' => Service::STATUSES],
                        'notes' => ['type' => 'string'],
                        'items' => ['type' => 'array'],
                    ],
                    'required' => ['device_name'],
                ],
            ],
            [
                'name' => 'update_service',
                'description' => 'Edit data servis IT (diagnosa, keluhan, biaya, daftar item sparepart/jasa, atau status).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'service_id' => ['type' => ['integer', 'string'], 'description' => 'ID, kode SVC-..., atau INV-SVC-...'],
                        'code' => ['type' => 'string'],
                        'device_name' => ['type' => 'string'],
                        'company_name' => ['type' => 'string'],
                        'problem_description' => ['type' => 'string'],
                        'diagnosis' => ['type' => 'string'],
                        'estimated_cost' => ['type' => 'integer'],
                        'status' => ['type' => 'string'],
                        'notes' => ['type' => 'string'],
                        'items' => ['type' => 'array'],
                    ],
                ],
            ],
            [
                'name' => 'update_service_status',
                'description' => 'Ubah status pengerjaan servis IT (received, checking, waiting_approval, processing, testing, ready, completed, cancelled).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'service_id' => ['type' => ['integer', 'string'], 'description' => 'ID, kode SVC-..., atau INV-SVC-...'],
                        'code' => ['type' => 'string'],
                        'status' => ['type' => 'string'],
                        'notes' => ['type' => 'string'],
                    ],
                    'required' => ['status'],
                ],
            ],
            [
                'name' => 'delete_service',
                'description' => 'Hapus tiket servis IT berdasarkan ID atau kode SVC-...',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'service_id' => ['type' => ['integer', 'string']],
                        'code' => ['type' => 'string'],
                    ],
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
            // Products & Stock
            'search_products_stock' => $this->handleSearchProductsStock($arguments),
            'get_low_stock_alerts' => $this->handleGetLowStockAlerts($arguments),
            'create_product' => ['product' => $this->crudService->createProduct($arguments)],
            'update_product' => $this->handleUpdateProduct($arguments),
            'update_product_stock' => $this->handleUpdateProductStock($arguments),
            'delete_product' => $this->handleDeleteProduct($arguments),

            // Customers
            'list_customers' => $this->handleListCustomers($arguments),
            'create_customer' => ['customer' => $this->crudService->formatCustomer($this->crudService->createCustomer($arguments))],
            'update_customer' => $this->handleUpdateCustomer($arguments),
            'delete_customer' => ['deleted' => $this->crudService->deleteCustomer($this->requireId($arguments, ['customer_id', 'id'], 'customer_id'))],

            // Orders
            'list_orders' => $this->handleListOrders($arguments),
            'get_order_detail' => $this->handleGetOrderDetail($arguments),
            'create_order' => ['order' => $this->agentApi->formatOrder($this->agentApi->createOrder($arguments))],
            'update_order' => $this->handleUpdateOrder($arguments),
            'update_order_status' => $this->handleUpdateOrderStatus($arguments),
            'delete_order' => ['deleted' => $this->crudService->deleteOrder($this->requireId($arguments, ['order_id', 'code', 'id'], 'order_id'))],

            // Invoices & Project Invoices
            'list_invoices' => $this->handleListInvoices($arguments),
            'get_invoice_status' => $this->handleGetInvoiceStatus($arguments),
            'create_invoice' => $this->handleCreateInvoice($arguments),
            'create_project_invoice' => ['invoice' => $this->invoiceService->formatProjectInvoice($this->invoiceService->createProjectInvoice($arguments))],
            'update_invoice_status' => $this->handleUpdateInvoiceStatus($arguments),
            'update_invoice' => $this->handleUpdateInvoice($arguments),
            'delete_invoice' => $this->handleDeleteInvoice($arguments),

            // IT Services
            'list_services' => $this->handleListServices($arguments),
            'create_service' => ['service' => $this->crudService->formatService($this->crudService->createService($arguments))],
            'update_service' => $this->handleUpdateService($arguments),
            'update_service_status' => $this->handleUpdateServiceStatus($arguments),
            'delete_service' => ['deleted' => $this->crudService->deleteService($this->requireId($arguments, ['service_id', 'code', 'id'], 'service_id'))],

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
    private function handleUpdateProduct(array $arguments): array
    {
        $identifier = $this->requireId($arguments, ['product_id', 'id', 'sku'], 'product_id');
        $payload = collect($arguments)->except(['product_id', 'id'])->all();

        return [
            'product' => $this->crudService->updateProduct($identifier, $payload),
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function handleUpdateProductStock(array $arguments): array
    {
        $identifier = $this->requireId($arguments, ['product_id', 'sku', 'id'], 'product_id');

        return $this->crudService->updateProductStock($identifier, $arguments);
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function handleDeleteProduct(array $arguments): array
    {
        $identifier = $this->requireId($arguments, ['product_id', 'sku', 'id'], 'product_id');

        return [
            'deleted' => $this->crudService->deleteProduct($identifier),
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function handleListCustomers(array $arguments): array
    {
        $paginator = $this->crudService->listCustomers($arguments);
        $customers = collect($paginator->items())
            ->map(fn (Customer $customer): array => $this->crudService->formatCustomer($customer))
            ->values()
            ->all();

        return [
            'customers' => $customers,
            'total' => $paginator->total(),
            'current_page' => $paginator->currentPage(),
            'per_page' => $paginator->perPage(),
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function handleUpdateCustomer(array $arguments): array
    {
        $id = $this->requireId($arguments, ['customer_id', 'id'], 'customer_id');
        $payload = collect($arguments)->except(['customer_id', 'id'])->all();

        return [
            'customer' => $this->crudService->formatCustomer($this->crudService->updateCustomer($id, $payload)),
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
        $identifier = $this->requireId($arguments, ['order_id', 'code', 'id'], 'order_id');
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
    private function handleUpdateOrder(array $arguments): array
    {
        $identifier = $this->requireId($arguments, ['order_id', 'code', 'id'], 'order_id');
        $payload = collect($arguments)->except(['order_id', 'code', 'id'])->all();
        $updated = $this->crudService->updateOrder($identifier, $payload);

        return [
            'order' => $this->agentApi->formatOrder($updated),
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function handleUpdateOrderStatus(array $arguments): array
    {
        $identifier = $this->requireId($arguments, ['order_id', 'code', 'id'], 'order_id');
        $updated = $this->crudService->updateOrderStatus($identifier, $arguments);

        return [
            'order' => $this->agentApi->formatOrder($updated),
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
        $identifier = $arguments['invoice_id'] ?? $arguments['code'] ?? $arguments['id'] ?? null;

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
    private function handleUpdateInvoiceStatus(array $arguments): array
    {
        $identifier = $this->requireId($arguments, ['invoice_id', 'code', 'id'], 'invoice_id');
        $explicitType = $arguments['invoice_type'] ?? null;

        return [
            'invoice' => $this->invoiceService->updateAnyInvoiceStatusFormatted($identifier, $arguments, $explicitType),
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function handleUpdateInvoice(array $arguments): array
    {
        $identifier = $this->requireId($arguments, ['invoice_id', 'code', 'id'], 'invoice_id');
        $explicitType = $arguments['invoice_type'] ?? null;
        $payload = collect($arguments)->except(['invoice_id', 'code', 'id', 'invoice_type'])->all();

        return [
            'invoice' => $this->invoiceService->updateAnyInvoiceFormatted($identifier, $payload, $explicitType),
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function handleDeleteInvoice(array $arguments): array
    {
        $identifier = $this->requireId($arguments, ['invoice_id', 'code', 'id'], 'invoice_id');
        $explicitType = $arguments['invoice_type'] ?? null;
        $cancelOrder = array_key_exists('cancel_order', $arguments)
            ? (bool) $arguments['cancel_order']
            : true;

        return [
            'deleted' => $this->invoiceService->deleteAnyInvoice($identifier, $explicitType, $cancelOrder),
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function handleListServices(array $arguments): array
    {
        $paginator = $this->crudService->listServices($arguments);
        $services = collect($paginator->items())
            ->map(fn (Service $service): array => $this->crudService->formatService($service))
            ->values()
            ->all();

        return [
            'services' => $services,
            'total' => $paginator->total(),
            'current_page' => $paginator->currentPage(),
            'per_page' => $paginator->perPage(),
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function handleUpdateService(array $arguments): array
    {
        $identifier = $this->requireId($arguments, ['service_id', 'code', 'id'], 'service_id');
        $payload = collect($arguments)->except(['service_id', 'code', 'id'])->all();

        return [
            'service' => $this->crudService->formatService($this->crudService->updateService($identifier, $payload)),
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function handleUpdateServiceStatus(array $arguments): array
    {
        $identifier = $this->requireId($arguments, ['service_id', 'code', 'id'], 'service_id');

        return [
            'service' => $this->crudService->formatService($this->crudService->updateServiceStatus($identifier, $arguments)),
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @param  array<int, string>  $keys
     */
    private function requireId(array $arguments, array $keys, string $primaryLabel): int|string
    {
        foreach ($keys as $key) {
            $val = $arguments[$key] ?? null;
            if ($val !== null && trim((string) $val) !== '') {
                return is_int($val) ? $val : trim((string) $val);
            }
        }

        throw new \DomainException("Parameter {$primaryLabel} wajib diisi.");
    }
}
