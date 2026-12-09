<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\ProjectInvoice;
use App\Services\InventoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AgentApiTest extends TestCase
{
    use RefreshDatabase;

    private const API_KEY = 'test-keetech-agent-secret-key-12345';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.keehub_agent.api_key' => self::API_KEY]);
    }

    /**
     * @return array<string, string>
     */
    private function agentHeaders(): array
    {
        return [
            'Authorization' => 'Bearer '.self::API_KEY,
        ];
    }

    public function test_request_without_api_key_is_rejected_with_401(): void
    {
        $response = $this->getJson('/api/v1/products');

        $response->assertUnauthorized()
            ->assertJson([
                'success' => false,
                'data' => null,
            ])
            ->assertJsonStructure(['success', 'message', 'data', 'meta']);
    }

    public function test_request_with_invalid_api_key_is_rejected_with_401(): void
    {
        $response = $this->withHeader('X-API-Key', 'wrong-key')
            ->getJson('/api/v1/orders');

        $response->assertUnauthorized()
            ->assertJsonPath('success', false);
    }

    public function test_products_endpoint_searches_stock_and_filters_low_stock_items(): void
    {
        $ssdCategory = Category::factory()->create(['name' => 'SSD Storage', 'slug' => 'ssd']);
        $ssdHealthy = Product::factory()->withInventory(stock: 12, minStock: 3)->create([
            'name' => 'Samsung 990 Pro SSD NVMe 1TB',
            'sku' => 'SSD-990PRO-1TB',
            'category_id' => $ssdCategory->id,
            'price' => 1850000,
        ]);
        $ssdLow = Product::factory()->withInventory(stock: 2, minStock: 5)->create([
            'name' => 'WD Black SN850X SSD NVMe 1TB',
            'sku' => 'SSD-SN850X-1TB',
            'category_id' => $ssdCategory->id,
            'price' => 1650000,
        ]);

        $searchResponse = $this->withHeaders($this->agentHeaders())
            ->getJson('/api/v1/products?q=990%20Pro&category=ssd');

        $searchResponse->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $ssdHealthy->id)
            ->assertJsonPath('data.0.price', 1850000)
            ->assertJsonPath('data.0.stock.current_stock', 12)
            ->assertJsonPath('data.0.stock.status', 'in_stock');

        $lowStockResponse = $this->withHeader('X-API-Key', self::API_KEY)
            ->getJson('/api/v1/products?low_stock=1');

        $lowStockResponse->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $ssdLow->id)
            ->assertJsonPath('data.0.stock.current_stock', 2)
            ->assertJsonPath('data.0.stock.status', 'low_stock');
    }

    public function test_product_detail_endpoint_includes_recent_stock_movements(): void
    {
        $product = Product::factory()->withInventory(stock: 5, minStock: 2)->create([
            'name' => 'Kingston KC3000 1TB',
            'price' => 1450000,
        ]);
        InventoryService::move($product, 'in', 3, null, null, 'Restock supplier');

        $response = $this->withHeaders($this->agentHeaders())
            ->getJson("/api/v1/products/{$product->id}");

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.id', $product->id)
            ->assertJsonPath('data.stock.current_stock', 8)
            ->assertJsonPath('data.recent_stock_movements.0.type', 'in')
            ->assertJsonPath('data.recent_stock_movements.0.stock_after', 8);
    }

    public function test_order_creation_rejects_insufficient_stock_with_422(): void
    {
        $customer = Customer::factory()->create();
        $product = Product::factory()->withInventory(stock: 2, minStock: 1)->create([
            'name' => 'RTX 4060 Ti 8GB',
            'price' => 6500000,
        ]);

        $response = $this->withHeaders($this->agentHeaders())
            ->postJson('/api/v1/orders', [
                'customer_id' => $customer->id,
                'items' => [
                    ['product_id' => $product->id, 'quantity' => 5],
                ],
            ]);

        $response->assertUnprocessable()
            ->assertJsonPath('success', false);
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_order_creation_and_listing_succeed_when_stock_is_available(): void
    {
        $product = Product::factory()->withInventory(stock: 10, minStock: 2)->create([
            'name' => 'Corsair Vengeance DDR5 32GB',
            'price' => 1900000,
        ]);

        $createResponse = $this->withHeaders($this->agentHeaders())
            ->postJson('/api/v1/orders', [
                'customer_name' => 'Mas Budi',
                'customer_whatsapp' => '6281234567890',
                'shipping_cost' => 25000,
                'items' => [
                    ['product_id' => $product->id, 'quantity' => 2],
                ],
            ]);

        $createResponse->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.subtotal', 3800000)
            ->assertJsonPath('data.total', 3825000)
            ->assertJsonPath('data.customer.name', 'Mas Budi');

        $listResponse = $this->withHeaders($this->agentHeaders())
            ->getJson('/api/v1/orders?status=pending&q=Budi');

        $listResponse->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function test_invoice_creation_from_customer_and_items_returns_201_and_deducts_stock(): void
    {
        $customer = Customer::factory()->create([
            'name' => 'Mas Budi Santoso',
            'whatsapp' => '628111222333',
        ]);
        $product = Product::factory()->withInventory(stock: 10, minStock: 2)->create([
            'name' => 'SSD NVMe Lexar NM790 1TB',
            'price' => 1350000,
        ]);

        $response = $this->withHeaders($this->agentHeaders())
            ->postJson('/api/v1/invoices', [
                'customer_id' => $customer->id,
                'discount' => 50000,
                'shipping' => 20000,
                'due_date' => '2026-12-25',
                'notes' => 'Invoice via Keetech Agent',
                'items' => [
                    ['product_id' => $product->id, 'quantity' => 2],
                    ['item_type' => 'labor', 'name' => 'Jasa Pasang & Migrasi OS', 'quantity' => 1, 'price' => 150000],
                ],
            ]);

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.invoice_type', 'store')
            ->assertJsonPath('data.status', 'unpaid')
            ->assertJsonPath('data.subtotal', 2850000)
            ->assertJsonPath('data.discount', 50000)
            ->assertJsonPath('data.shipping', 20000)
            ->assertJsonPath('data.total', 2820000)
            ->assertJsonPath('data.remaining_amount', 2820000);

        $this->assertSame(8, $product->inventory()->firstOrFail()->current_stock);
        $this->assertDatabaseHas('stock_movements', [
            'product_id' => $product->id,
            'type' => 'out',
            'quantity' => -2,
            'stock_before' => 10,
            'stock_after' => 8,
        ]);
    }

    public function test_invoice_creation_from_existing_order_id_returns_201_and_confirms_order(): void
    {
        $customer = Customer::factory()->create();
        $product = Product::factory()->withInventory(stock: 6, minStock: 1)->create([
            'price' => 500000,
        ]);

        $orderResponse = $this->withHeaders($this->agentHeaders())
            ->postJson('/api/v1/orders', [
                'customer_id' => $customer->id,
                'items' => [
                    ['product_id' => $product->id, 'quantity' => 2],
                ],
            ]);
        $orderId = (int) $orderResponse->json('data.id');
        $this->assertSame(6, $product->inventory()->firstOrFail()->current_stock);

        $invoiceResponse = $this->withHeaders($this->agentHeaders())
            ->postJson('/api/v1/invoices', [
                'order_id' => $orderId,
                'notes' => 'Issued from existing order',
            ]);

        $invoiceResponse->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.order_id', $orderId)
            ->assertJsonPath('data.total', 1000000)
            ->assertJsonPath('data.order.status', 'confirmed');

        $this->assertSame(4, $product->inventory()->firstOrFail()->current_stock);
    }

    public function test_invoice_pdf_endpoint_returns_signed_url_and_streams_pdf(): void
    {
        $customer = Customer::factory()->create(['name' => 'Pelanggan PDF']);
        $product = Product::factory()->withInventory(stock: 5, minStock: 1)->create(['price' => 750000]);

        $createResponse = $this->withHeaders($this->agentHeaders())
            ->postJson('/api/v1/invoices', [
                'customer_id' => $customer->id,
                'items' => [
                    ['product_id' => $product->id, 'quantity' => 1],
                ],
            ]);
        $invoice = Invoice::query()->findOrFail($createResponse->json('data.id'));

        $urlResponse = $this->withHeaders($this->agentHeaders())
            ->getJson("/api/v1/invoices/{$invoice->id}/pdf");

        $urlResponse->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.code', $invoice->code);

        $signedUrl = (string) $urlResponse->json('data.download_url');
        $this->assertNotEmpty($signedUrl);

        $pdfResponse = $this->get($signedUrl);
        $pdfResponse->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $pdfResponse->headers->get('Content-Type'));

        $this->getJson("/api/v1/invoices/{$invoice->id}/pdf/stream")
            ->assertForbidden();
    }

    public function test_unified_invoices_endpoint_returns_both_store_and_project_invoices(): void
    {
        $product = Product::factory()->withInventory(stock: 5, minStock: 1)->create(['price' => 1200000]);

        $this->withHeaders($this->agentHeaders())->postJson('/api/v1/invoices', [
            'customer_name' => 'Pelanggan Toko',
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertCreated();

        $this->withHeaders($this->agentHeaders())->postJson('/api/v1/project-invoices', [
            'project_name' => 'Sistem Informasi Klinik & Apotek',
            'project_type' => 'system',
            'client_name' => 'dr. Hendra Wijaya',
            'client_company' => 'Klinik Sehat Sentosa',
            'payment_term' => 'dp',
            'paid_amount' => 5000000,
            'items' => [
                ['item_name' => 'Modul Rekam Medis & Kasir', 'quantity' => 1, 'unit' => 'Paket', 'price' => 12000000],
            ],
        ])->assertCreated();

        $unifiedResponse = $this->withHeaders($this->agentHeaders())
            ->getJson('/api/v1/invoices');

        $unifiedResponse->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.summary.total_count', 2)
            ->assertJsonPath('meta.summary.project_invoices_count', 1)
            ->assertJsonPath('meta.summary.store_invoices_count', 1)
            ->assertJsonPath('meta.summary.total_billed', 13200000)
            ->assertJsonPath('meta.summary.total_paid', 5000000)
            ->assertJsonPath('meta.summary.total_remaining', 8200000);
    }

    public function test_project_invoice_full_crud_and_status_updates_work_via_rest_and_pdf(): void
    {
        $createResponse = $this->withHeaders($this->agentHeaders())
            ->postJson('/api/v1/project-invoices', [
                'project_name' => 'Website Company Profile PT Maju Bersama',
                'project_type' => 'website',
                'client_name' => 'Bpk. Rudi Hartono',
                'client_company' => 'PT Maju Bersama',
                'client_phone' => '628122334455',
                'discount' => 500000,
                'items' => [
                    ['item_name' => 'UI/UX & Frontend Next.js', 'quantity' => 1, 'unit' => 'Paket', 'price' => 4500000],
                    ['item_name' => 'CMS Admin & Hosting Setup', 'quantity' => 1, 'unit' => 'Paket', 'price' => 2500000],
                ],
            ]);

        $createResponse->assertCreated()
            ->assertJsonPath('data.invoice_type', 'project')
            ->assertJsonPath('data.subtotal', 7000000)
            ->assertJsonPath('data.discount', 500000)
            ->assertJsonPath('data.total', 6500000)
            ->assertJsonPath('data.status', 'unpaid');

        $projectCode = (string) $createResponse->json('data.code');
        $this->assertStringStartsWith('INV-KTC', $projectCode);

        // Update items & discount via polymorphic /api/v1/invoices/{code}
        $updateResponse = $this->withHeaders($this->agentHeaders())
            ->patchJson("/api/v1/invoices/{$projectCode}", [
                'discount' => 0,
                'items' => [
                    ['item_name' => 'Fullstack Website + SEO', 'quantity' => 1, 'unit' => 'Paket', 'price' => 8000000],
                ],
            ]);

        $updateResponse->assertOk()
            ->assertJsonPath('data.subtotal', 8000000)
            ->assertJsonPath('data.total', 8000000)
            ->assertJsonCount(1, 'data.items');

        // Update status to paid (auto sets paid_amount = total)
        $statusResponse = $this->withHeaders($this->agentHeaders())
            ->patchJson("/api/v1/project-invoices/{$projectCode}/status", [
                'status' => 'paid',
            ]);

        $statusResponse->assertOk()
            ->assertJsonPath('data.status', 'paid')
            ->assertJsonPath('data.paid_amount', 8000000)
            ->assertJsonPath('data.remaining_amount', 0);

        // Stream PDF via signed URL
        $pdfMetaResponse = $this->withHeaders($this->agentHeaders())
            ->getJson("/api/v1/project-invoices/{$projectCode}/pdf");
        $pdfMetaResponse->assertOk();
        $signedPdfUrl = (string) $pdfMetaResponse->json('data.download_url');
        $this->get($signedPdfUrl)->assertOk();

        // Delete Project Invoice
        $deleteResponse = $this->withHeaders($this->agentHeaders())
            ->deleteJson("/api/v1/project-invoices/{$projectCode}");

        $deleteResponse->assertOk()
            ->assertJsonPath('data.code', $projectCode);
        $this->assertSame(0, ProjectInvoice::query()->count());
    }

    public function test_store_invoice_status_update_records_payment_and_delete_reverses_stock(): void
    {
        $product = Product::factory()->withInventory(stock: 10, minStock: 2)->create(['price' => 1000000]);

        $createResponse = $this->withHeaders($this->agentHeaders())
            ->postJson('/api/v1/invoices', [
                'customer_name' => 'Pak Joko',
                'items' => [['product_id' => $product->id, 'quantity' => 3]],
            ]);

        $invoiceCode = (string) $createResponse->json('data.code');
        $invoiceId = (int) $createResponse->json('data.id');
        $this->assertSame(7, $product->inventory()->firstOrFail()->current_stock);

        // Change status to paid -> records Payment so recalculateStatus stays paid
        $paidResponse = $this->withHeaders($this->agentHeaders())
            ->patchJson("/api/v1/invoices/{$invoiceCode}/status", [
                'status' => 'paid',
                'payment_method' => 'qris',
            ]);

        $paidResponse->assertOk()
            ->assertJsonPath('data.status', 'paid')
            ->assertJsonPath('data.paid_amount', 3000000)
            ->assertJsonPath('data.remaining_amount', 0);
        $this->assertDatabaseHas('payments', [
            'invoice_id' => $invoiceId,
            'amount' => 3000000,
            'method' => 'qris',
        ]);

        // Delete invoice -> cancels order & reverses stock back to 10
        $this->withHeaders($this->agentHeaders())
            ->deleteJson("/api/v1/invoices/{$invoiceCode}")
            ->assertOk();

        $this->assertDatabaseMissing('invoices', ['id' => $invoiceId]);
        $this->assertSame(10, $product->inventory()->firstOrFail()->current_stock);
    }

    public function test_mcp_json_rpc_supports_reading_all_invoices_and_full_invoice_crud(): void
    {
        $product = Product::factory()->withInventory(stock: 4, minStock: 5)->create([
            'name' => 'Adata Legend 960 SSD NVMe 1TB',
            'price' => 1400000,
        ]);

        $listToolsResponse = $this->withHeaders($this->agentHeaders())
            ->postJson('/api/v1/mcp', [
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'tools/list',
            ]);

        $listToolsResponse->assertOk();
        $toolNames = collect($listToolsResponse->json('result.tools'))->pluck('name')->all();
        $this->assertCount(28, $toolNames);
        $this->assertContains('create_product', $toolNames);
        $this->assertContains('update_product_stock', $toolNames);
        $this->assertContains('update_order_status', $toolNames);
        $this->assertContains('create_project_invoice', $toolNames);
        $this->assertContains('update_invoice_status', $toolNames);
        $this->assertContains('update_service_status', $toolNames);
        $this->assertContains('create_customer', $toolNames);

        // 1. Create Store Invoice via MCP
        $createStoreCall = $this->withHeaders($this->agentHeaders())
            ->postJson('/api/v1/mcp', [
                'jsonrpc' => '2.0',
                'id' => 2,
                'method' => 'tools/call',
                'params' => [
                    'name' => 'create_invoice',
                    'arguments' => [
                        'customer_name' => 'Mas Budi Chat',
                        'customer_whatsapp' => '628999888777',
                        'items' => [
                            ['product_id' => $product->id, 'quantity' => 1],
                        ],
                    ],
                ],
            ]);
        $createStoreCall->assertOk()->assertJsonPath('result.isError', false);

        // 2. Create Keetech Project Invoice (/admin/project-invoices) via MCP
        $createProjectCall = $this->withHeaders($this->agentHeaders())
            ->postJson('/api/v1/mcp', [
                'jsonrpc' => '2.0',
                'id' => 3,
                'method' => 'tools/call',
                'params' => [
                    'name' => 'create_project_invoice',
                    'arguments' => [
                        'project_name' => 'Aplikasi Kasir & Inventory Cloud',
                        'project_type' => 'web_app',
                        'client_name' => 'Ibu Sari',
                        'client_company' => 'CV Berkah Makmur',
                        'payment_term' => 'dp',
                        'items' => [
                            ['item_name' => 'Lisensi & Custom Modul POS', 'quantity' => 1, 'unit' => 'Paket', 'price' => 10000000],
                        ],
                    ],
                ],
            ]);

        $createProjectCall->assertOk()
            ->assertJsonPath('result.isError', false)
            ->assertJsonPath('result.structuredContent.invoice.invoice_type', 'project')
            ->assertJsonPath('result.structuredContent.invoice.total', 10000000);
        $projectCode = (string) $createProjectCall->json('result.structuredContent.invoice.code');
        $projectId = (int) $createProjectCall->json('result.structuredContent.invoice.id');

        // 3. List ALL invoices via MCP -> both Store & Project invoices appear together!
        $listAllCall = $this->withHeaders($this->agentHeaders())
            ->postJson('/api/v1/mcp', [
                'jsonrpc' => '2.0',
                'id' => 4,
                'method' => 'tools/call',
                'params' => [
                    'name' => 'list_invoices',
                    'arguments' => ['source' => 'all'],
                ],
            ]);

        $listAllCall->assertOk()
            ->assertJsonPath('result.isError', false)
            ->assertJsonPath('result.structuredContent.summary.total_count', 2)
            ->assertJsonPath('result.structuredContent.summary.project_invoices_count', 1)
            ->assertJsonPath('result.structuredContent.summary.store_invoices_count', 1);

        // 4. Update Project Invoice status using Indonesian alias "lunas" & numeric ID fallback (when no colliding Store ID)
        $updateStatusCall = $this->withHeaders($this->agentHeaders())
            ->postJson('/api/v1/mcp', [
                'jsonrpc' => '2.0',
                'id' => 5,
                'method' => 'tools/call',
                'params' => [
                    'name' => 'update_invoice_status',
                    'arguments' => [
                        'code' => $projectCode,
                        'status' => 'lunas',
                    ],
                ],
            ]);

        $updateStatusCall->assertOk()
            ->assertJsonPath('result.isError', false)
            ->assertJsonPath('result.structuredContent.invoice.id', $projectId)
            ->assertJsonPath('result.structuredContent.invoice.status', 'paid')
            ->assertJsonPath('result.structuredContent.invoice.paid_amount', 10000000);

        // 5. Delete Project Invoice via MCP
        $deleteCall = $this->withHeaders($this->agentHeaders())
            ->postJson('/api/v1/mcp', [
                'jsonrpc' => '2.0',
                'id' => 6,
                'method' => 'tools/call',
                'params' => [
                    'name' => 'delete_invoice',
                    'arguments' => [
                        'invoice_id' => $projectCode,
                    ],
                ],
            ]);

        $deleteCall->assertOk()
            ->assertJsonPath('result.isError', false)
            ->assertJsonPath('result.structuredContent.deleted.code', $projectCode);
    }

    public function test_products_and_stock_full_crud_works_via_rest(): void
    {
        $createResponse = $this->withHeaders($this->agentHeaders())
            ->postJson('/api/v1/products', [
                'name' => 'TeamGroup MP44L SSD NVMe 1TB',
                'category_name' => 'SSD NVMe',
                'brand_name' => 'TeamGroup',
                'price' => 1150000,
                'cost_price' => 980000,
                'initial_stock' => 15,
                'min_stock' => 3,
            ]);

        $createResponse->assertCreated()
            ->assertJsonPath('data.price', 1150000)
            ->assertJsonPath('data.stock.current_stock', 15);

        $productId = (int) $createResponse->json('data.id');

        $updateResponse = $this->withHeaders($this->agentHeaders())
            ->patchJson("/api/v1/products/{$productId}", [
                'price' => 1200000,
                'min_stock' => 5,
            ]);

        $updateResponse->assertOk()
            ->assertJsonPath('data.price', 1200000)
            ->assertJsonPath('data.stock.min_stock', 5);

        $stockResponse = $this->withHeaders($this->agentHeaders())
            ->patchJson("/api/v1/products/{$productId}/stock", [
                'action' => 'out',
                'quantity' => 4,
                'notes' => 'Dipakai rakitan PC',
            ]);

        $stockResponse->assertOk()
            ->assertJsonPath('data.product.stock.current_stock', 11)
            ->assertJsonPath('data.movement.type', 'out');

        $this->withHeaders($this->agentHeaders())
            ->deleteJson("/api/v1/products/{$productId}")
            ->assertOk();

        $this->assertDatabaseMissing('products', ['id' => $productId]);
    }

    public function test_orders_update_status_jump_and_delete_manage_stock_accurately(): void
    {
        $product = Product::factory()->withInventory(stock: 10, minStock: 2)->create(['price' => 500000]);

        $orderResponse = $this->withHeaders($this->agentHeaders())
            ->postJson('/api/v1/orders', [
                'customer_name' => 'Pak Hendro',
                'items' => [['product_id' => $product->id, 'quantity' => 4]],
            ]);
        $orderCode = (string) $orderResponse->json('data.code');
        $this->assertSame(10, $product->inventory()->firstOrFail()->current_stock);

        // Edit order shipping_cost & discount
        $this->withHeaders($this->agentHeaders())
            ->patchJson("/api/v1/orders/{$orderCode}", [
                'shipping_cost' => 30000,
                'discount' => 100000,
            ])
            ->assertOk()
            ->assertJsonPath('data.total', 1930000);

        // Direct status jump pending -> completed deducts stock accurately
        $this->withHeaders($this->agentHeaders())
            ->patchJson("/api/v1/orders/{$orderCode}/status", [
                'status' => 'selesai',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'completed');

        $this->assertSame(6, $product->inventory()->firstOrFail()->current_stock);

        // Delete order reverses deducted stock
        $this->withHeaders($this->agentHeaders())
            ->deleteJson("/api/v1/orders/{$orderCode}")
            ->assertOk();

        $this->assertSame(10, $product->inventory()->firstOrFail()->current_stock);
    }

    public function test_services_and_customers_full_crud_and_status_updates_work(): void
    {
        $customerResponse = $this->withHeaders($this->agentHeaders())
            ->postJson('/api/v1/customers', [
                'name' => 'PT Nusantara Digital',
                'whatsapp' => '6281122334455',
                'email' => 'it@nusantara.co.id',
            ]);
        $customerResponse->assertCreated();
        $customerId = (int) $customerResponse->json('data.id');

        $this->withHeaders($this->agentHeaders())
            ->patchJson("/api/v1/customers/{$customerId}", [
                'notes' => 'Klien kontrak maintenance',
            ])
            ->assertOk()
            ->assertJsonPath('data.notes', 'Klien kontrak maintenance');

        $serviceResponse = $this->withHeaders($this->agentHeaders())
            ->postJson('/api/v1/services', [
                'customer_id' => $customerId,
                'company_name' => 'PT Nusantara Digital',
                'device_name' => 'Laptop Lenovo ThinkPad X1 Carbon',
                'service_type' => 'install_windows',
                'problem_description' => 'BSOD & SSD penuh',
                'items' => [
                    ['item_type' => 'labor', 'name' => 'Install Ulang Windows 11 Pro & Backup', 'quantity' => 1, 'price' => 250000],
                ],
            ]);

        $serviceResponse->assertCreated()
            ->assertJsonPath('data.total_cost', 250000)
            ->assertJsonPath('data.status', 'received');

        $serviceCode = (string) $serviceResponse->json('data.code');

        $this->withHeaders($this->agentHeaders())
            ->patchJson("/api/v1/services/{$serviceCode}/status", [
                'status' => 'completed',
                'notes' => 'Unit sudah diambil klien',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'completed');

        $this->withHeaders($this->agentHeaders())
            ->deleteJson("/api/v1/services/{$serviceCode}")
            ->assertOk();
        $this->assertDatabaseMissing('services', ['code' => $serviceCode]);

        $this->withHeaders($this->agentHeaders())
            ->deleteJson("/api/v1/customers/{$customerId}")
            ->assertOk();
        $this->assertDatabaseMissing('customers', ['id' => $customerId]);
    }
}
