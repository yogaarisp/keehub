<p align="center">
  <img src="public/logo-192.png" width="110" alt="KeeHub Logo">
</p>

<h1 align="center">KeeHub — Build. Buy. Upgrade.</h1>

<p align="center">
  <strong>Platform E-Commerce Hardware PC, Interactive PC Builder, Manajemen Servis Komputer &amp; Generator Invoice Project IT</strong><br>
  Dikembangkan oleh <strong>KEETECH IT SOLUTION</strong>
</p>

<p align="center">
  <img src="https://img.shields.io/badge/Laravel-13-FF2D20?style=for-the-badge&logo=laravel&logoColor=white" alt="Laravel 13">
  <img src="https://img.shields.io/badge/PHP-8.3%2B-777BB4?style=for-the-badge&logo=php&logoColor=white" alt="PHP 8.3+">
  <img src="https://img.shields.io/badge/Filament-v3-FDAE4B?style=for-the-badge&logo=laravel&logoColor=white" alt="Filament v3">
  <img src="https://img.shields.io/badge/Tailwind_CSS-38B2AC?style=for-the-badge&logo=tailwind-css&logoColor=white" alt="Tailwind CSS">
  <img src="https://img.shields.io/badge/PWA-Ready-5A0FC8?style=for-the-badge&logo=pwa&logoColor=white" alt="PWA Ready">
</p>

---

## Tentang Project

**KeeHub** adalah aplikasi web terpadu (*all-in-one business platform*) yang menggabungkan **toko online komponen PC (Storefront)**, **simulasi rakit PC interaktif (PC Builder)**, **sistem manajemen bengkel & servis IT (Service Tracker)**, serta **generator invoice project software/website** di bawah naungan **KEETECH IT SOLUTION**.

Dibangun menggunakan **Laravel 13** dan **Filament Admin v3**, aplikasi ini dirancang responsif untuk perangkat mobile maupun desktop, mendukung **Progressive Web App (PWA)**, serta dilengkapi pencetakan dokumen PDF profesional dan struk kasir thermal.

---

## Preview Tampilan

<table>
  <tr>
    <th width="65%" align="center">Tampilan Desktop (Storefront &amp; Hero)</th>
    <th width="35%" align="center">Tampilan Mobile (PWA Ready)</th>
  </tr>
  <tr>
    <td align="center" valign="middle">
      <img src="docs/screenshots/desktop-storefront.jpg" alt="KeeHub Desktop Storefront" width="100%" />
    </td>
    <td align="center" valign="middle">
      <img src="docs/screenshots/mobile-pwa.jpg" alt="KeeHub Mobile PWA Layout" width="230" />
    </td>
  </tr>
</table>

---

## Fitur Utama

### 1. Storefront E-Commerce & PC Rakitan (PWA Ready)
- Katalog produk komponen komputer, networking, dan paket **PC Rakitan** siap pakai (`/shop`, `/pc-rakitan`).
- Sistem keranjang belanja, checkout, pencatatan pembayaran, dan pelacakan pengiriman.
- Mendukung **Progressive Web App (PWA)** agar dapat diinstal layaknya aplikasi native di mobile dan desktop.

### 2. Interactive PC Builder
- Simulasi merakit PC secara online (`/pc-builder`) dengan **pengecekan kompatibilitas komponen otomatis** (CPU, Motherboard, RAM, GPU, PSU, Casing, dll.).
- Simpan & bagikan tautan konfigurasi rakitan PC ke klien atau tambahkan langsung seluruh komponen ke keranjang belanja.

### 3. Manajemen Servis Komputer & Live Service Tracker
- **Pelacakan Publik (`/service/request`):** Pelanggan dapat mengajukan permintaan servis baru dan memantau progres pengerjaan secara real-time.
- **Tiket Servis Fleksibel:** Mendukung pencatatan multi-unit perangkat maupun layanan kunjungan/jasa tanpa unit fisik.
- **Fleksibilitas Sumber Part & Tagihan:** Membedakan part dari stok internal **KeeHub** atau **Vendor** (dengan opsi ditagihkan ke klien atau dicatat ke Work Order saja / `Rp 0` di invoice klien).
- **Cetak Dokumen:** Work Order PDF, Invoice Servis PDF berstempel resmi, serta **Struk Kasir Thermal 58mm**.

### 4. Invoice Project Aplikasi & Website (`KEETECH IT SOLUTION`)
- Modul penagihan khusus B2B & proyek pembuatan aplikasi/website (`/admin/project-invoices`) dengan identitas murni **KEETECH IT SOLUTION**.
- Mendukung tahapan termin pembayaran (**Full Payment**, **DP / Uang Muka**, **Termin / UAT**, **Pelunasan**, atau **Retainer**).
- Rincian *Scope of Work* dinamis dengan kalkulasi otomatis subtotal, diskon, PPN, nominal DP masuk, dan sisa tagihan.
- Export PDF berdesain modern & clean serta tombol **Kirim Tagihan via WhatsApp** langsung ke klien.

### 5. Backoffice & Admin Panel (Filament v3)
- Manajemen Produk, Kategori, Brand, Inventaris, & Riwayat Pergerakan Stok.
- Penawaran Harga (*Quotation* PDF), Order, Pembayaran, Quality Control (QC), dan Manajemen Pelanggan.
- Pengaturan toko terpusat lengkap dengan **Live Preview** tampilan Invoice A4 dan Struk Thermal.

---

## Tech Stack

| Komponen | Teknologi |
| :--- | :--- |
| **Backend Framework** | Laravel 13 (PHP 8.3+) |
| **Admin Panel** | Filament v3.2 |
| **Frontend & Styling** | Blade, Tailwind CSS, Alpine.js, Vite |
| **Database** | MySQL / SQLite |
| **PDF & Dokumen** | `barryvdh/laravel-dompdf`, `maatwebsite/excel`, `simplesoftwareio/simple-qrcode` |
| **Audit & Media** | `spatie/laravel-activitylog`, `intervention/image` |
| **Testing & Style** | PHPUnit 12, Laravel Pint |

---

## Cara Menjalankan di Lokal

1. **Clone repository**
   ```bash
   git clone https://github.com/yogaarisp/keehub.git
   cd keehub
   ```

2. **Install dependency PHP & JavaScript**
   ```bash
   composer install
   npm install && npm run build
   ```

3. **Konfigurasi environment**
   ```bash
   cp .env.example .env
   php artisan key:generate
   ```
   Sesuaikan konfigurasi database (`DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`) pada file `.env`.

4. **Jalankan migrasi & seeder**
   ```bash
   php artisan migrate --seed
   php artisan storage:link
   ```

5. **Jalankan server lokal**
   ```bash
   php artisan serve
   ```
   Akses storefront di `http://localhost:8000` dan admin panel di `http://localhost:8000/admin`.

---

## Pengujian (Testing)

Jalankan seluruh test suite menggunakan PHPUnit:

```bash
php artisan test
```

---

## Kontak & Lisensi

Dikembangkan oleh **KEETECH IT SOLUTION**  
Website: [https://keetech.my.id](https://keetech.my.id) • Email: `kotak.melbu@gmail.com`

Proyek ini menggunakan lisensi [MIT License](https://opensource.org/licenses/MIT).
