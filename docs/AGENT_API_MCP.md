# KeeHub & KEETECH Internal Agent REST API & MCP Server

Dokumentasi integrasi **Internal REST API (`/api/v1`)** dan **Model Context Protocol (MCP) Server** untuk **Keetech Agent** (cek stok produk, kelola pesanan, baca **semua invoice** termasuk `/admin/project-invoices`, serta **full CRUD & ubah status invoice** lewat chat).

---

## 1. Konfigurasi `.env`

Tambahkan variabel berikut pada file `.env` di server KeeHub:

```dotenv
KEEHUB_AGENT_API_KEY=ganti_dengan_secret_token_minimal_32_karakter
```

> Nilai ini dibaca melalui `config('services.keehub_agent.api_key')`. Setelah mengubah `.env` di produksi, jalankan `php artisan optimize:clear` dan `php artisan config:cache`.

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

### Produk, Stok & Pesanan
| Method | Endpoint | Deskripsi |
| --- | --- | --- |
| `GET` | `/api/v1/products` | Cari produk & cek stok (`?q=...&category=...&low_stock=1&per_page=20`) |
| `GET` | `/api/v1/products/{id}` | Detail produk (ID atau SKU) + spesifikasi + 20 mutasi stok terakhir |
| `GET` | `/api/v1/orders` | Daftar pesanan terbaru (`?status=pending&q=Budi&per_page=20`) |
| `GET` | `/api/v1/orders/{identifier}` | Detail pesanan (ID atau kode `ORD-...`) + riwayat status |
| `POST` | `/api/v1/orders` | Buat pesanan baru (validasi stok otomatis sebelum create) |
| `GET` | `/api/v1/quotations` | Daftar quotation (`?status=...&q=...`) |

### Semua Invoice Gabungan & Invoice Toko (`/api/v1/invoices`)
> Secara default `GET /api/v1/invoices` mengembalikan **gabungan semua invoice**: **Invoice Project Keetech (`/admin/project-invoices`, `INV-KTC-...`)**, **Invoice Toko KeeHub (`INV-...`)**, dan **Invoice Servis IT (`INV-SVC-...`)**, lengkap dengan `meta.summary`!

| Method | Endpoint | Deskripsi |
| --- | --- | --- |
| `GET` | `/api/v1/invoices` | Baca semua invoice (`?source=all\|project\|store\|service&status=...&q=...`) |
| `POST` | `/api/v1/invoices` | Buat invoice baru (otomatis buat Project Invoice jika `invoice_type="project"` / `project_name` diisi, atau Store Invoice jika `items`/`order_id`) |
| `GET` | `/api/v1/invoices/{identifier}` | Detail invoice (otomatis mendeteksi `INV-KTC-...`, `INV-...`, atau `INV-SVC-...`) |
| `PUT` / `PATCH` | `/api/v1/invoices/{identifier}` | Edit/revisi invoice beserta daftar item & hitung ulang total otomatis |
| `PATCH` | `/api/v1/invoices/{identifier}/status` | Ubah status pembayaran (`paid`, `partial`, `unpaid`, `draft`, `cancelled`, `void`) + `paid_amount` |
| `DELETE` | `/api/v1/invoices/{identifier}` | Hapus invoice (`INV-KTC-...` maupun `INV-...`) |
| `GET` | `/api/v1/invoices/{id}/pdf` | Ambil link PDF (`public_pdf_url` & signed `download_url`, atau `?stream=1` untuk stream PDF) |

### Khusus Invoice Project Keetech (`/api/v1/project-invoices` ↔ `/admin/project-invoices`)
| Method | Endpoint | Deskripsi |
| --- | --- | --- |
| `GET` | `/api/v1/project-invoices` | Daftar Project Invoice Keetech (`?status=...&project_type=...&q=...`) |
| `POST` | `/api/v1/project-invoices` | Buat Project Invoice baru (`INV-KTC-...`) |
| `GET` | `/api/v1/project-invoices/{identifier}` | Detail Project Invoice (ID atau `INV-KTC-...`) |
| `PUT` / `PATCH` | `/api/v1/project-invoices/{identifier}` | Edit Project Invoice & item scope pekerjaan |
| `PATCH` | `/api/v1/project-invoices/{identifier}/status` | Ubah status Project Invoice (`draft`, `unpaid`, `partial`, `paid`, `cancelled`) |
| `DELETE` | `/api/v1/project-invoices/{identifier}` | Hapus Project Invoice |
| `GET` | `/api/v1/project-invoices/{identifier}/pdf` | Link PDF publik (`/invoice/project/{code}`), signed URL, atau stream DomPDF (`?stream=1`) |

---

## 4. Contoh `curl`

### A. Baca Semua Invoice (Toko + Project Keetech + Servis)

```bash
curl -s -X GET "https://keehub.keetech.my.id/api/v1/invoices?source=all" \
  -H "Authorization: Bearer $KEEHUB_AGENT_API_KEY" \
  -H "Accept: application/json"
```

### B. Buat Invoice Project Keetech Baru (`/admin/project-invoices`)

```bash
curl -s -X POST "https://keehub.keetech.my.id/api/v1/project-invoices" \
  -H "Authorization: Bearer $KEEHUB_AGENT_API_KEY" \
  -H "Content-Type: application/json" \
  -d '{
    "project_name": "Pengembangan Website Company Profile & ERP",
    "project_type": "web_app",
    "client_name": "Bpk. Ahmad Fauzi",
    "client_company": "PT Surya Kencana Abadi",
    "client_phone": "6281234567890",
    "payment_term": "dp",
    "payment_term_label": "DP 50% sebelum development",
    "discount": 500000,
    "paid_amount": 4500000,
    "status": "partial",
    "items": [
      {
        "item_name": "Frontend Web App & Dashboard",
        "description": "Desain UI/UX responsive dan manajemen role",
        "quantity": 1,
        "unit": "Paket",
        "price": 5500000
      },
      {
        "item_name": "Backend API & Integrasi Payment Gateway",
        "quantity": 1,
        "unit": "Paket",
        "price": 4000000
      }
    ]
  }'
```

### C. Ubah Status Invoice Menjadi Lunas (`paid`)

```bash
# Bisa pakai kode INV-KTC-... (Project) maupun INV-... (Toko)
curl -s -X PATCH "https://keehub.keetech.my.id/api/v1/invoices/INV-KTC-20261209-0001/status" \
  -H "Authorization: Bearer $KEEHUB_AGENT_API_KEY" \
  -H "Content-Type: application/json" \
  -d '{
    "status": "paid"
  }'
```

### D. Edit / Revisi Item Invoice & Hapus Invoice

```bash
# Revisi item / nominal
curl -s -X PATCH "https://keehub.keetech.my.id/api/v1/project-invoices/INV-KTC-20261209-0001" \
  -H "Authorization: Bearer $KEEHUB_AGENT_API_KEY" \
  -H "Content-Type: application/json" \
  -d '{
    "discount": 1000000,
    "notes": "Diskon khusus loyal client"
  }'

# Hapus invoice
curl -s -X DELETE "https://keehub.keetech.my.id/api/v1/invoices/INV-KTC-20261209-0001" \
  -H "Authorization: Bearer $KEEHUB_AGENT_API_KEY"
```

---

## 5. Konfigurasi & Tools MCP Server (`POST /api/v1/mcp`)

Endpoint MCP mendukung **MCP Streamable HTTP (JSON-RPC 2.0)** pada `POST /api/v1/mcp` (`protocolVersion`: `2025-03-26` / `2024-11-05`), serta endpoint REST helper di `GET /api/v1/mcp/tools` dan `POST /api/v1/mcp/tools/{tool}`.

### Daftar 11 Tools MCP untuk Keetech Agent
1. `search_products_stock` — Cari produk berdasarkan kata kunci/kategori & cek stok.
2. `get_low_stock_alerts` — Daftar barang stok menipis atau habis (`current_stock <= min_stock`).
3. `list_orders` — Daftar pesanan terbaru.
4. `get_order_detail` — Detail lengkap satu pesanan (`ORD-...`).
5. `list_invoices` — **Baca SEMUA invoice gabungan** (Project Invoice Keetech `/admin/project-invoices` `INV-KTC-...`, Invoice Toko `INV-...`, dan Servis `INV-SVC-...`) beserta total piutang & ringkasan.
6. `get_invoice_status` — Cek detail, status pembayaran, sisa tagihan, dan link PDF dari kode invoice apa pun (`INV-KTC-...`, `INV-...`, `INV-SVC-...`).
7. `create_invoice` — Buat invoice baru (mendukung `invoice_type: "store"` maupun `"project"`).
8. `create_project_invoice` — Buat **Invoice Project Keetech (`INV-KTC-...`)** langsung ke `/admin/project-invoices` lengkap dengan termin, scope item, dan link PDF publik.
9. `update_invoice_status` — Ubah status invoice (`paid`, `partial`, `unpaid`, `draft`, `cancelled`, `void`) + catat pembayaran/DP.
10. `update_invoice` — Edit/revisi penuh data invoice & daftar item (`INV-KTC-...` maupun `INV-...`).
11. `delete_invoice` — Hapus invoice (`INV-KTC-...` maupun `INV-...`).

### Contoh Konfigurasi MCP Client (`mcpServers`)

```json
{
  "mcpServers": {
    "keehub": {
      "type": "http",
      "url": "https://keehub.keetech.my.id/api/v1/mcp",
      "headers": {
        "Authorization": "Bearer GANTI_DENGAN_KEEHUB_AGENT_API_KEY"
      }
    }
  }
}
```
