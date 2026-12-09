<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Product;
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

    public function test_mcp_json_rpc_lists_all_required_tools_and_executes_tool_calls(): void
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

        $listToolsResponse->assertOk()
            ->assertJsonPath('jsonrpc', '2.0')
            ->assertJsonPath('id', 1);

        $toolNames = collect($listToolsResponse->json('result.tools'))->pluck('name')->all();
        $this->assertSame([
            'search_products_stock',
            'get_low_stock_alerts',
            'list_orders',
            'get_order_detail',
            'create_invoice',
            'get_invoice_status',
        ], $toolNames);

        $lowStockCall = $this->withHeaders($this->agentHeaders())
            ->postJson('/api/v1/mcp', [
                'jsonrpc' => '2.0',
                'id' => 2,
                'method' => 'tools/call',
                'params' => [
                    'name' => 'get_low_stock_alerts',
                    'arguments' => ['limit' => 10],
                ],
            ]);

        $lowStockCall->assertOk()
            ->assertJsonPath('result.isError', false)
            ->assertJsonPath('result.structuredContent.count', 1)
            ->assertJsonPath('result.structuredContent.alerts.0.id', $product->id);

        $createInvoiceCall = $this->withHeaders($this->agentHeaders())
            ->postJson('/api/v1/mcp', [
                'jsonrpc' => '2.0',
                'id' => 3,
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

        $createInvoiceCall->assertOk()
            ->assertJsonPath('result.isError', false)
            ->assertJsonPath('result.structuredContent.invoice.total', 1400000);

        $invoiceCode = (string) $createInvoiceCall->json('result.structuredContent.invoice.code');

        $statusCall = $this->withHeaders($this->agentHeaders())
            ->postJson('/api/v1/mcp', [
                'jsonrpc' => '2.0',
                'id' => 4,
                'method' => 'tools/call',
                'params' => [
                    'name' => 'get_invoice_status',
                    'arguments' => [
                        'code' => $invoiceCode,
                    ],
                ],
            ]);

        $statusCall->assertOk()
            ->assertJsonPath('result.isError', false)
            ->assertJsonPath('result.structuredContent.invoice.code', $invoiceCode)
            ->assertJsonPath('result.structuredContent.invoice.status', 'unpaid');
    }
}
