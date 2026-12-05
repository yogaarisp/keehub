<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Invoice Project - {{ $invoice->code }}</title>
    <style>
        @page {
            margin: 28px 34px;
        }
        body {
            font-family: 'Helvetica Neue', Helvetica, Arial, sans-serif;
            color: #1e293b;
            font-size: 10px;
            line-height: 1.5;
            margin: 0;
            padding: 0;
            background-color: #ffffff;
        }

        /* Top Brand Accent */
        .top-accent {
            height: 4px;
            background-color: #0284c7;
            margin-bottom: 18px;
            border-radius: 2px;
        }

        /* Header */
        .header-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 18px;
        }
        .brand-mark {
            font-size: 24px;
            font-weight: 900;
            color: #0f172a;
            letter-spacing: 1.5px;
            line-height: 1;
        }
        .brand-mark span {
            color: #0284c7;
        }
        .brand-company {
            font-size: 9.5px;
            font-weight: 700;
            color: #334155;
            letter-spacing: 0.8px;
            margin-top: 4px;
            text-transform: uppercase;
        }
        .brand-tagline {
            font-size: 8.5px;
            color: #0284c7;
            font-weight: 600;
            margin-top: 1px;
        }
        .brand-contact {
            font-size: 8.5px;
            color: #64748b;
            margin-top: 6px;
            line-height: 1.45;
        }

        .doc-meta {
            text-align: right;
            vertical-align: top;
        }
        .doc-label {
            font-size: 9px;
            font-weight: 700;
            color: #64748b;
            text-transform: uppercase;
            letter-spacing: 2px;
        }
        .doc-title {
            font-size: 22px;
            font-weight: 900;
            color: #0f172a;
            letter-spacing: 1px;
            margin: 2px 0 0 0;
            line-height: 1.1;
        }
        .doc-code {
            font-size: 11.5px;
            font-weight: 700;
            color: #0284c7;
            margin-top: 3px;
        }
        .badge-status {
            display: inline-block;
            padding: 3px 10px;
            border-radius: 99px;
            font-size: 8.5px;
            font-weight: 800;
            text-transform: uppercase;
            margin-top: 6px;
            letter-spacing: 0.6px;
        }
        .status-paid { background: #ecfdf5; color: #047857; border: 1px solid #a7f3d0; }
        .status-unpaid { background: #fef2f2; color: #b91c1c; border: 1px solid #fecaca; }
        .status-partial { background: #fffbeb; color: #b45309; border: 1px solid #fde68a; }
        .status-draft { background: #f8fafc; color: #475569; border: 1px solid #e2e8f0; }
        .status-cancelled { background: #f3f4f6; color: #6b7280; border: 1px solid #d1d5db; }

        /* Quick Date Strip */
        .meta-strip {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 16px;
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 6px;
        }
        .meta-strip td {
            padding: 8px 12px;
            border-right: 1px solid #e2e8f0;
            vertical-align: top;
        }
        .meta-strip td:last-child {
            border-right: none;
        }
        .meta-strip-lbl {
            font-size: 7.5px;
            text-transform: uppercase;
            letter-spacing: 0.7px;
            color: #64748b;
            font-weight: 700;
            margin-bottom: 2px;
        }
        .meta-strip-val {
            font-size: 9.5px;
            font-weight: 700;
            color: #0f172a;
        }

        /* Info Grid (Client & Project) */
        .info-grid {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 18px;
        }
        .info-card {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 6px;
            padding: 11px 13px;
            vertical-align: top;
        }
        .info-card-title {
            margin: 0 0 7px 0;
            font-size: 8px;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 0.9px;
            color: #0284c7;
            border-bottom: 1px solid #f1f5f9;
            padding-bottom: 5px;
        }
        .client-name {
            font-size: 11px;
            font-weight: 800;
            color: #0f172a;
            margin-bottom: 2px;
        }
        .client-company {
            font-size: 9.5px;
            font-weight: 700;
            color: #0284c7;
            margin-bottom: 4px;
        }
        .client-detail {
            font-size: 9px;
            color: #475569;
            line-height: 1.45;
        }
        .project-title {
            font-size: 10.5px;
            font-weight: 800;
            color: #0f172a;
            margin-bottom: 5px;
            line-height: 1.35;
        }
        .info-kv {
            width: 100%;
            border-collapse: collapse;
            font-size: 9px;
        }
        .info-kv td {
            padding: 2px 0;
            vertical-align: top;
        }
        .info-kv .k {
            width: 34%;
            color: #64748b;
        }
        .info-kv .v {
            width: 66%;
            font-weight: 600;
            color: #0f172a;
        }

        /* Items Table (Modern Clean Hairline) */
        table.items-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 16px;
        }
        table.items-table th {
            background-color: #f8fafc;
            color: #334155;
            font-size: 8px;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 0.7px;
            padding: 8px 8px;
            text-align: left;
            border-top: 2px solid #0f172a;
            border-bottom: 1.5px solid #cbd5e1;
        }
        table.items-table th.num, table.items-table td.num {
            text-align: right;
        }
        table.items-table th.center, table.items-table td.center {
            text-align: center;
        }
        table.items-table td {
            padding: 9px 8px;
            border-bottom: 1px solid #f1f5f9;
            font-size: 9.5px;
            vertical-align: top;
        }
        table.items-table tbody tr:last-child td {
            border-bottom: 1.5px solid #e2e8f0;
        }
        .item-no {
            color: #94a3b8;
            font-weight: 700;
            font-size: 9px;
        }
        .item-title {
            font-weight: 700;
            color: #0f172a;
            font-size: 10px;
        }
        .item-desc {
            font-size: 8.5px;
            color: #64748b;
            margin-top: 2px;
            line-height: 1.4;
            white-space: pre-line;
        }

        /* Summary & Payment */
        .summary-container {
            width: 100%;
            border-collapse: collapse;
            margin-top: 4px;
        }
        .payment-card {
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-left: 3px solid #0284c7;
            border-radius: 5px;
            padding: 9px 11px;
            font-size: 8.5px;
            color: #475569;
            line-height: 1.5;
        }
        .payment-card-title {
            font-size: 8px;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 0.6px;
            color: #0f172a;
            margin-bottom: 4px;
        }
        .notes-card {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 5px;
            padding: 9px 11px;
            font-size: 8px;
            color: #475569;
            line-height: 1.45;
            margin-top: 8px;
        }
        .notes-card strong {
            color: #0f172a;
            font-size: 8.5px;
        }

        .totals-box {
            border: 1px solid #e2e8f0;
            border-radius: 6px;
            overflow: hidden;
        }
        .totals-table {
            width: 100%;
            border-collapse: collapse;
        }
        .totals-table td {
            padding: 5px 10px;
            font-size: 9.5px;
            color: #475569;
        }
        .totals-table td.num {
            text-align: right;
            font-weight: 700;
            color: #0f172a;
        }
        .totals-table tr.grand td {
            border-top: 1.5px solid #e2e8f0;
            background-color: #f8fafc;
            font-size: 11px;
            font-weight: 800;
            color: #0f172a;
            padding: 7px 10px;
        }
        .totals-table tr.paid td {
            color: #047857;
            font-weight: 600;
            border-top: 1px solid #f1f5f9;
        }
        .totals-table tr.paid td.num {
            color: #047857;
        }
        .totals-table tr.remaining td {
            background-color: #f0f9ff;
            border-top: 1.5px solid #bae6fd;
            color: #0369a1;
            font-weight: 900;
            font-size: 11.5px;
            padding: 8px 10px;
        }
        .totals-table tr.remaining td.num {
            color: #0369a1;
        }

        /* Signatures */
        .signatures {
            margin-top: 28px;
            width: 100%;
            border-collapse: collapse;
        }
        .signatures td {
            width: 50%;
            text-align: center;
            vertical-align: top;
            font-size: 9.5px;
        }
        .sig-role {
            font-size: 8.5px;
            color: #64748b;
            margin-top: 2px;
        }
        .sig-line {
            margin: 46px auto 5px auto;
            width: 60%;
            border-bottom: 1px solid #cbd5e1;
        }
        .sig-name {
            font-weight: 800;
            color: #0f172a;
            font-size: 10px;
        }

        /* Footer */
        .footer {
            margin-top: 24px;
            border-top: 1px solid #f1f5f9;
            padding-top: 8px;
            text-align: center;
            font-size: 8px;
            color: #94a3b8;
            letter-spacing: 0.3px;
        }
    </style>
</head>
<body>
    <div class="top-accent"></div>

    <!-- HEADER RESMI KEETECH -->
    <table class="header-table">
        <tr>
            <td style="width: 58%; vertical-align: top;">
                <div class="brand-mark">KEE<span>TECH</span></div>
                <div class="brand-company">KEETECH IT SOLUTION</div>
                <div class="brand-tagline">Software Engineering &bull; Web &amp; Mobile Apps &bull; IT Solutions</div>
                <div class="brand-contact">
                    Jl. Pudaksari V Bumirejo, Semarang &bull; WhatsApp: {{ \App\Models\Setting::get('whatsapp_number', '0857-9941-0169') }}<br>
                    Email: kotak.melbu@gmail.com &bull; Website: https://keetech.my.id
                </div>
            </td>
            <td class="doc-meta" style="width: 42%;">
                <div class="doc-label">Official Document</div>
                <div class="doc-title">INVOICE</div>
                <div class="doc-code">{{ $invoice->code }}</div>
                <div>
                    <span class="badge-status status-{{ $invoice->status }}">
                        {{ strtoupper(\App\Models\ProjectInvoice::STATUSES[$invoice->status] ?? $invoice->status) }}
                    </span>
                </div>
            </td>
        </tr>
    </table>

    <!-- METADATA STRIP -->
    <table class="meta-strip">
        <tr>
            <td style="width: 24%;">
                <div class="meta-strip-lbl">Tanggal Terbit</div>
                <div class="meta-strip-val">{{ $invoice->invoice_date->format('d M Y') }}</div>
            </td>
            <td style="width: 24%;">
                <div class="meta-strip-lbl">Jatuh Tempo</div>
                <div class="meta-strip-val">{{ $invoice->due_date ? $invoice->due_date->format('d M Y') : '-' }}</div>
            </td>
            <td style="width: 52%;">
                <div class="meta-strip-lbl">Tahapan / Termin Pembayaran</div>
                <div class="meta-strip-val" style="color: #0284c7;">{{ $invoice->paymentTermLabel() }}</div>
            </td>
        </tr>
    </table>

    <!-- INFORMASI KLIEN & PROJECT -->
    <table class="info-grid">
        <tr>
            <td class="info-card" style="width: 48.5%;">
                <div class="info-card-title">Ditagihkan Kepada</div>
                <div class="client-name">{{ $invoice->client_name }}</div>
                @if($invoice->client_company)
                    <div class="client-company">{{ $invoice->client_company }}</div>
                @endif
                <div class="client-detail">
                    @if($invoice->client_phone)
                        Telp / WA: {{ $invoice->client_phone }}<br>
                    @endif
                    @if($invoice->client_email)
                        Email: {{ $invoice->client_email }}<br>
                    @endif
                    @if($invoice->client_address)
                        {{ $invoice->client_address }}
                    @endif
                </div>
            </td>
            <td style="width: 3%;"></td>
            <td class="info-card" style="width: 48.5%;">
                <div class="info-card-title">Ringkasan Project</div>
                <div class="project-title">{{ $invoice->project_name }}</div>
                <table class="info-kv">
                    <tr>
                        <td class="k">Kategori:</td>
                        <td class="v">{{ $invoice->projectTypeLabel() }}</td>
                    </tr>
                    <tr>
                        <td class="k">Status Tagihan:</td>
                        <td class="v">{{ \App\Models\ProjectInvoice::STATUSES[$invoice->status] ?? $invoice->status }}</td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>

    <!-- TABEL RINCIAN SCOPE OF WORK -->
    <table class="items-table">
        <thead>
            <tr>
                <th class="center" style="width: 5%;">No</th>
                <th style="width: 49%;">Deskripsi Pekerjaan / Modul</th>
                <th class="center" style="width: 8%;">Qty</th>
                <th class="center" style="width: 11%;">Satuan</th>
                <th class="num" style="width: 13%;">Harga</th>
                <th class="num" style="width: 14%;">Total</th>
            </tr>
        </thead>
        <tbody>
            @forelse($invoice->items as $index => $item)
                <tr>
                    <td class="center item-no">{{ str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT) }}</td>
                    <td>
                        <div class="item-title">{{ $item->item_name }}</div>
                        @if($item->description)
                            <div class="item-desc">{{ $item->description }}</div>
                        @endif
                    </td>
                    <td class="center">{{ $item->quantity }}</td>
                    <td class="center">{{ $item->unit }}</td>
                    <td class="num">Rp {{ number_format($item->price, 0, ',', '.') }}</td>
                    <td class="num"><strong>Rp {{ number_format($item->total, 0, ',', '.') }}</strong></td>
                </tr>
            @empty
                <tr>
                    <td colspan="6" class="center" style="padding: 20px; color: #94a3b8;">Tidak ada rincian pekerjaan.</td>
                </tr>
            @endforelse
        </tbody>
    </table>

    <!-- RINGKASAN FINANSIAL & INSTRUKSI PEMBAYARAN -->
    <table class="summary-container">
        <tr>
            <!-- KIRI: INSTRUKSI PEMBAYARAN & SYARAT -->
            <td style="width: 53%; vertical-align: top; padding-right: 16px;">
                <div class="payment-card">
                    <div class="payment-card-title">Instruksi Pembayaran (Bank Transfer)</div>
                    Bank: <strong>{{ $invoice->bank_name ?: \App\Models\Setting::get('bank_name', 'BCA') }}</strong><br>
                    No. Rekening: <strong>{{ $invoice->bank_account_number ?: \App\Models\Setting::get('bank_account_number', '8030808861') }}</strong><br>
                    Atas Nama: <strong>{{ $invoice->bank_account_holder ?: \App\Models\Setting::get('bank_account_holder', 'KEETECH IT SOLUTION') }}</strong><br>
                    <span style="font-size: 7.5px; color: #64748b;">*Cantumkan nomor invoice <strong>{{ $invoice->code }}</strong> pada berita transfer.</span>
                </div>

                @if($invoice->terms || $invoice->notes)
                    <div class="notes-card">
                        @if($invoice->terms)
                            <strong>Syarat &amp; Ketentuan Project:</strong><br>
                            {!! nl2br(e($invoice->terms)) !!}<br>
                        @endif
                        @if($invoice->notes)
                            <strong style="margin-top: 5px; display: inline-block;">Catatan &amp; Garansi:</strong><br>
                            {!! nl2br(e($invoice->notes)) !!}
                        @endif
                    </div>
                @else
                    <div class="notes-card">
                        <strong>Ketentuan &amp; Garansi Pembuatan Software:</strong><br>
                        1. Penyerahan source code &amp; akses admin dilakukan setelah pelunasan.<br>
                        2. Termasuk garansi perbaikan bug teknis selama 30 hari sejak serah terima.<br>
                        3. Penambahan fitur di luar scope dicatat sebagai addendum terpisah.
                    </div>
                @endif
            </td>

            <!-- KANAN: TOTALS -->
            <td style="width: 47%; vertical-align: top;">
                <div class="totals-box">
                    <table class="totals-table">
                        <tr>
                            <td>Subtotal Pekerjaan</td>
                            <td class="num">Rp {{ number_format($invoice->subtotal, 0, ',', '.') }}</td>
                        </tr>
                        @if($invoice->discount > 0)
                            <tr>
                                <td style="color: #b91c1c;">Potongan Diskon</td>
                                <td class="num" style="color: #b91c1c;">-Rp {{ number_format($invoice->discount, 0, ',', '.') }}</td>
                            </tr>
                        @endif
                        @if($invoice->tax > 0)
                            <tr>
                                <td>PPN / Pajak</td>
                                <td class="num">Rp {{ number_format($invoice->tax, 0, ',', '.') }}</td>
                            </tr>
                        @endif
                        <tr class="grand">
                            <td>Total Tagihan</td>
                            <td class="num">Rp {{ number_format($invoice->total, 0, ',', '.') }}</td>
                        </tr>
                        @if($invoice->paid_amount > 0)
                            <tr class="paid">
                                <td>Telah Dibayar (DP / Masuk)</td>
                                <td class="num">Rp {{ number_format($invoice->paid_amount, 0, ',', '.') }}</td>
                            </tr>
                        @endif
                        <tr class="remaining">
                            <td>Sisa Pembayaran</td>
                            <td class="num">Rp {{ number_format($invoice->remainingAmount(), 0, ',', '.') }}</td>
                        </tr>
                    </table>
                </div>
            </td>
        </tr>
    </table>

    <!-- TANDA TANGAN -->
    <table class="signatures">
        <tr>
            <td>
                <div>Hormat kami,</div>
                <div class="sig-role">KEETECH IT SOLUTION</div>
                <div class="sig-line"></div>
                <div class="sig-name">{{ $invoice->signer_name ?: 'Keetech Finance & Billing' }}</div>
            </td>
            <td>
                <div>Diterima &amp; Disetujui Oleh,</div>
                <div class="sig-role">Klien / Authorized Representative</div>
                <div class="sig-line"></div>
                <div class="sig-name">{{ $invoice->client_name }}</div>
                @if($invoice->client_company)
                    <div style="font-size: 8.5px; color: #64748b; margin-top: 1px;">{{ $invoice->client_company }}</div>
                @endif
            </td>
        </tr>
    </table>

    <!-- FOOTER RESMI KEETECH -->
    <div class="footer">
        KEETECH IT SOLUTION &bull; Software Engineering, Web Development &amp; IT Cloud Solutions &bull; Dokumen resmi diterbitkan oleh sistem Keetech
    </div>
</body>
</html>
