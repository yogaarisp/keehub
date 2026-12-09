# KeeHub & KEETECH Internal Agent REST API & MCP Server (Full CRUD)

Dokumentasi integrasi **Internal REST API (`/api/v1`)** dan **Model Context Protocol (MCP) Server** untuk **Keetech Agent** — mencakup **Full CRUD + Ubah Status** pada seluruh modul utama:
- **Invoice Gabungan & Invoice Project Keetech (`/admin/project-invoices`)**
- **Pesanan / Orders (`/admin/orders`)**
- **Produk & Mutasi Stok (`/admin/products` & `/admin/inventories`)**
- **Servis IT (`/admin/services`)**
- **Pelanggan / Klien (`/admin/customers`)**

---

## 1. Konfigurasi `.env`

Tambahkan variabel berikut pada file `.env` di server KeeHub:

```dotenv
KEEHUB_AGENT_API_KEY=ganti_dengan_secret_token_minimal_32_karakter
```

> Setelah mengubah `.env` di produksi, jalankan `php artisan optimize:clear` dan `php artisan config:cache`.

---

## 2. Autentikasi & Format Response

Setiap request ke `/api/v1/*` wajib menyertakan salah satu header berikut:
- `Authorization: Bearer <KEEHUB_AGENT_API_KEY>`
- `X-API-Key: <KEEHUB_AGENT_API_KEY>`

Seluruh endpoint REST mengembalikan format JSON konsisten (`success`, `message`, `data`, `meta`).

---

## 3. Daftar Lengkap Endpoint REST API (`/api/v1`)

### A. Produk & Stok (`Products & Inventory`)
| Method | Endpoint | Deskripsi |
| --- | --- | --- |
| `GET` | `/api/v1/products` | Cari produk & cek stok (`?q=...&category=...&low_stock=1`) |
| `POST` | `/api/v1/products` | Tambah produk baru beserta stok awal (`initial_stock`, `min_stock`) |
| `GET` | `/api/v1/products/{id}` | Detail produk (ID atau SKU) + 20 mutasi stok terakhir |
| `PUT` / `PATCH` | `/api/v1/products/{id}` | Edit produk (nama, harga, modal, status aktif, stok) |
| `PATCH` | `/api/v1/products/{id}/stock` | Tambah/kurangi/set stok (`action`: `in`, `out`, `set`, `adjustment`) |
| `DELETE` | `/api/v1/products/{id}` | Hapus produk |

### B. Pelanggan / Klien (`Customers`)
| Method | Endpoint | Deskripsi |
| --- | --- | --- |
| `GET` | `/api/v1/customers` | Daftar/cari pelanggan (`?q=...`) |
| `POST` | `/api/v1/customers` | Tambah pelanggan baru |
| `GET` | `/api/v1/customers/{id}` | Detail pelanggan |
| `PUT` / `PATCH` | `/api/v1/customers/{id}` | Edit data pelanggan |
| `DELETE` | `/api/v1/customers/{id}` | Hapus pelanggan |

### C. Pesanan Toko (`Orders`)
| Method | Endpoint | Deskripsi |
| --- | --- | --- |
| `GET` | `/api/v1/orders` | Daftar pesanan (`?status=...&q=...`) |
| `POST` | `/api/v1/orders` | Buat pesanan baru (validasi stok otomatis) |
| `GET` | `/api/v1/orders/{identifier}` | Detail pesanan (ID atau `ORD-...`) + riwayat status |
| `PUT` / `PATCH` | `/api/v1/orders/{identifier}` | Edit pesanan & item (otomatis hitung ulang total order & invoice) |
| `PATCH` | `/api/v1/orders/{identifier}/status` | Ubah status pesanan (`pending`, `confirmed`, `processing`, `ready`, `shipped`, `completed`, `cancelled`) |
| `DELETE` | `/api/v1/orders/{identifier}` | Hapus pesanan & kembalikan stok otomatis |

### D. Semua Invoice Gabungan & Invoice Toko (`/api/v1/invoices`)
> `GET /api/v1/invoices` otomatis menampilkan gabungan **Invoice Project Keetech (`INV-KTC-...`)**, **Invoice Toko (`INV-...`)**, dan **Invoice Servis (`INV-SVC-...`)**. Endpoint update/status/delete otomatis mendeteksi tipe invoice dari kode maupun ID!

| Method | Endpoint | Deskripsi |
| --- | --- | --- |
| `GET` | `/api/v1/invoices` | Baca semua invoice (`?source=all\|project\|store\|service&status=...&q=...`) |
| `POST` | `/api/v1/invoices` | Buat Invoice Toko (`INV-...`) atau Project (`invoice_type="project"`) |
| `GET` | `/api/v1/invoices/{identifier}` | Detail invoice (`INV-KTC-...`, `INV-...`, `INV-SVC-...`, atau ID) |
| `PUT` / `PATCH` | `/api/v1/invoices/{identifier}` | Edit/revisi invoice beserta daftar item & hitung ulang total |
| `PATCH` | `/api/v1/invoices/{identifier}/status` | Ubah status (`paid`/`lunas`, `partial`/`dp`, `unpaid`, `draft`, `cancelled`/`batal`, `void`) |
| `DELETE` | `/api/v1/invoices/{identifier}` | Hapus invoice |
| `GET` | `/api/v1/invoices/{id}/pdf` | Ambil URL PDF atau stream PDF (`?stream=1`) |

### E. Khusus Invoice Project Keetech (`/api/v1/project-invoices` ↔ `/admin/project-invoices`)
| Method | Endpoint | Deskripsi |
| --- | --- | --- |
| `GET` | `/api/v1/project-invoices` | Daftar Project Invoice (`?status=...&project_type=...&q=...`) |
| `POST` | `/api/v1/project-invoices` | Buat Project Invoice baru (`INV-KTC-...`) |
| `GET` | `/api/v1/project-invoices/{identifier}` | Detail Project Invoice |
| `PUT` / `PATCH` | `/api/v1/project-invoices/{identifier}` | Edit Project Invoice & item scope pekerjaan |
| `PATCH` | `/api/v1/project-invoices/{identifier}/status` | Ubah status Project Invoice |
| `DELETE` | `/api/v1/project-invoices/{identifier}` | Hapus Project Invoice |
| `GET` | `/api/v1/project-invoices/{identifier}/pdf` | Link PDF publik (`/invoice/project/{code}`), signed URL, atau stream PDF |

### F. Servis IT (`/api/v1/services` ↔ `/admin/services`)
| Method | Endpoint | Deskripsi |
| --- | --- | --- |
| `GET` | `/api/v1/services` | Daftar tiket servis IT (`?status=...&q=...`) |
| `POST` | `/api/v1/services` | Buat tiket servis baru (`SVC-...` & `INV-SVC-...`) |
| `GET` | `/api/v1/services/{identifier}` | Detail servis (ID, `SVC-...`, atau `INV-SVC-...`) |
| `PUT` / `PATCH` | `/api/v1/services/{identifier}` | Edit diagnosa, keluhan, biaya, maupun item servis |
| `PATCH` | `/api/v1/services/{identifier}/status` | Ubah status pengerjaan servis (`received`, `checking`, `waiting_approval`, `processing`, `testing`, `ready`, `completed`, `cancelled`) |
| `DELETE` | `/api/v1/services/{identifier}` | Hapus tiket servis |

---

## 4. Daftar 28 Tools MCP Server (`POST /api/v1/mcp`)

Endpoint MCP mendukung **MCP Streamable HTTP (JSON-RPC 2.0)** pada `POST /api/v1/mcp` serta REST helper di `GET /api/v1/mcp/tools` dan `POST /api/v1/mcp/tools/{tool}`.

### Produk & Stok (6 Tools)
- `search_products_stock`, `get_low_stock_alerts`, `create_product`, `update_product`, `update_product_stock`, `delete_product`

### Pelanggan / Customers (4 Tools)
- `list_customers`, `create_customer`, `update_customer`, `delete_customer`

### Pesanan / Orders (6 Tools)
- `list_orders`, `get_order_detail`, `create_order`, `update_order`, `update_order_status`, `delete_order`

### Invoice Gabungan & Project Invoice Keetech (7 Tools)
- `list_invoices`, `get_invoice_status`, `create_invoice`, `create_project_invoice`, `update_invoice_status`, `update_invoice`, `delete_invoice`

### Servis IT (5 Tools)
- `list_services`, `create_service`, `update_service`, `update_service_status`, `delete_service`

---

## 5. Konfigurasi MCP Client (`mcpServers`)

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
