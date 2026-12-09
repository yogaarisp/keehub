# KeeHub Internal Agent REST API & MCP Server

Dokumentasi integrasi **Internal REST API (`/api/v1`)** dan **Model Context Protocol (MCP) Server** KeeHub untuk **Keetech Agent** (cek stok produk, kelola pesanan, serta pembuatan & cetak PDF invoice via chat).

---

## 1. Konfigurasi `.env`

Tambahkan variabel berikut pada file `.env` di server KeeHub:

```dotenv
KEEHUB_AGENT_API_KEY=ganti_dengan_secret_token_minimal_32_karakter
```

> Nilai ini dibaca melalui `config('services.keehub_agent.api_key')`. Setelah mengubah `.env` di produksi, jalankan `php artisan config:clear` atau `php artisan config:cache`.

---

## 2. Autentikasi & Format Response

Setiap request ke `/api/v1/*` wajib menyertakan salah satu header berikut:

- `Authorization: Bearer <KEEHUB_AGENT_API_KEY>`
- `X-API-Key: <KEEHUB_AGENT_API_KEY>`

Seluruh endpoint REST mengembalikan struktur JSON konsisten:

```json
{
  "success": true,
  "message": "OK",
  "data": {},
  "meta": {}
}
```

---

## 3. Daftar Endpoint REST API (`/api/v1`)

| Method | Endpoint | Deskripsi |
| --- | --- | --- |
| `GET` | `/api/v1/products` | Cari produk & cek stok (`?q=...&category=...&low_stock=1&per_page=20`) |
| `GET` | `/api/v1/products/{id}` | Detail produk (ID atau SKU) + spesifikasi + 20 mutasi stok terakhir |
| `GET` | `/api/v1/orders` | Daftar pesanan terbaru (`?status=pending&q=Budi&per_page=20`) |
| `GET` | `/api/v1/orders/{identifier}` | Detail pesanan (ID atau kode `ORD-...`) + riwayat status |
| `POST` | `/api/v1/orders` | Buat pesanan baru (validasi stok otomatis sebelum create) |
| `GET` | `/api/v1/invoices` | Daftar & cek status invoice (`?status=unpaid&q=Budi`) |
| `GET` | `/api/v1/invoices/{identifier}` | Detail invoice (ID atau kode `INV-...`) + link PDF |
| `POST` | `/api/v1/invoices` | Buat invoice baru (dari `order_id`, `quotation_id`, atau `customer` + `items`) & kurangi stok |
| `GET` | `/api/v1/invoices/{id}/pdf` | Return signed URL download PDF (`?stream=1` atau `?download=1` untuk stream file PDF langsung) |
| `GET` | `/api/v1/quotations` | Daftar quotation (`?status=...&q=...`) |
| `POST` | `/api/v1/mcp` | Endpoint MCP Streamable HTTP (JSON-RPC 2.0) |
| `GET` | `/api/v1/mcp/tools` | Daftar definisi & JSON Schema tools MCP via REST |
| `POST` | `/api/v1/mcp/tools/{tool}` | Eksekusi langsung tool MCP via REST |

---

## 4. Contoh `curl`

### A. Cek Stok Produk (`SSD NVMe`)

```bash
curl -s -X GET "https://keehub.ketech.my.id/api/v1/products?q=NVMe" \
  -H "Authorization: Bearer $KEEHUB_AGENT_API_KEY" \
  -H "Accept: application/json"
```

### B. Cek Produk Stok Menipis (`low_stock=1`)

```bash
curl -s -X GET "https://keehub.ketech.my.id/api/v1/products?low_stock=1" \
  -H "X-API-Key: $KEEHUB_AGENT_API_KEY" \
  -H "Accept: application/json"
```

### C. Buat Pesanan Baru

```bash
curl -s -X POST "https://keehub.ketech.my.id/api/v1/orders" \
  -H "Authorization: Bearer $KEEHUB_AGENT_API_KEY" \
  -H "Content-Type: application/json" \
  -H "Accept: application/json" \
  -d '{
    "customer_name": "Mas Budi",
    "customer_whatsapp": "6281234567890",
    "channel": "whatsapp",
    "shipping_cost": 15000,
    "items": [
      { "product_id": 1, "quantity": 2 }
    ]
  }'
```

### D. Buat Invoice Baru (Otomatis Hitung Total & Kurangi Stok)

Bisa dibuat langsung dengan `customer_id` / `customer_name` + `items` (atau cukup kirim `{"order_id": 12}`):

```bash
curl -s -X POST "https://keehub.ketech.my.id/api/v1/invoices" \
  -H "Authorization: Bearer $KEEHUB_AGENT_API_KEY" \
  -H "Content-Type: application/json" \
  -H "Accept: application/json" \
  -d '{
    "customer_name": "Mas Budi",
    "customer_whatsapp": "6281234567890",
    "due_date": "2026-12-20",
    "discount": 50000,
    "shipping": 0,
    "notes": "Pembelian via WhatsApp Keetech Agent",
    "items": [
      { "product_id": 1, "quantity": 1 },
      { "item_type": "labor", "name": "Jasa Pasang & Clone OS", "quantity": 1, "price": 150000 }
    ]
  }'
```

### E. Ambil Link Download atau Stream PDF Invoice

```bash
# Return JSON berisi signed download_url (berlaku 60 menit, bisa dikirim ke WhatsApp)
curl -s -X GET "https://keehub.ketech.my.id/api/v1/invoices/1/pdf" \
  -H "Authorization: Bearer $KEEHUB_AGENT_API_KEY"

# Stream binary PDF langsung
curl -s -L "https://keehub.ketech.my.id/api/v1/invoices/1/pdf?stream=1" \
  -H "Authorization: Bearer $KEEHUB_AGENT_API_KEY" \
  --output invoice.pdf
```

---

## 5. Konfigurasi & Penggunaan MCP Server

Endpoint MCP mendukung protokol **MCP Streamable HTTP (JSON-RPC 2.0)** pada `POST /api/v1/mcp` (`protocolVersion`: `2025-03-26` / `2024-11-05`).

### Tools yang Tersedia
1. `search_products_stock` — Cari produk berdasarkan kata kunci/kategori & cek stok.
2. `get_low_stock_alerts` — Daftar produk dengan stok menipis atau habis (`current_stock <= min_stock`).
3. `list_orders` — Daftar pesanan terbaru dengan filter `status` & `q`.
4. `get_order_detail` — Detail lengkap pesanan (`order_id` atau kode `ORD-...`).
5. `create_invoice` — Buat invoice baru (dari `order_id` atau customer + `items`) & kurangi stok.
6. `get_invoice_status` — Cek status pembayaran invoice, sisa tagihan, dan signed URL PDF.

### Contoh Konfigurasi MCP Client (`mcpServers`)

Untuk MCP client yang mendukung Streamable HTTP langsung (OpenClaw, Cursor, Claude Code, n8n MCP Client):

```json
{
  "mcpServers": {
    "keehub": {
      "type": "http",
      "url": "https://keehub.ketech.my.id/api/v1/mcp",
      "headers": {
        "Authorization": "Bearer GANTI_DENGAN_KEEHUB_AGENT_API_KEY"
      }
    }
  }
}
```

Atau menggunakan bridge `mcp-remote` untuk client berbasis `stdio` (seperti Claude Desktop):

```json
{
  "mcpServers": {
    "keehub": {
      "command": "npx",
      "args": [
        "-y",
        "mcp-remote",
        "https://keehub.ketech.my.id/api/v1/mcp",
        "--header",
        "Authorization: Bearer GANTI_DENGAN_KEEHUB_AGENT_API_KEY"
      ]
    }
  }
}
```

### Contoh Panggilan JSON-RPC MCP (`tools/call`)

```bash
curl -s -X POST "https://keehub.ketech.my.id/api/v1/mcp" \
  -H "Authorization: Bearer $KEEHUB_AGENT_API_KEY" \
  -H "Content-Type: application/json" \
  -d '{
    "jsonrpc": "2.0",
    "id": 1,
    "method": "tools/call",
    "params": {
      "name": "search_products_stock",
      "arguments": {
        "q": "SSD"
      }
    }
  }'
```
