<?php

use App\Http\Controllers\Api\V1\InvoiceController;
use App\Http\Controllers\Api\V1\McpController;
use App\Http\Controllers\Api\V1\OrderController;
use App\Http\Controllers\Api\V1\ProductController;
use App\Http\Controllers\Api\V1\ProjectInvoiceController;
use Illuminate\Support\Facades\Route;

Route::get('/invoices/{invoice}/pdf/stream', [InvoiceController::class, 'signedStream'])
    ->middleware(['signed', 'throttle:60,1'])
    ->name('api.v1.invoices.pdf.stream');

Route::get('/project-invoices/{projectInvoice}/pdf/stream', [ProjectInvoiceController::class, 'signedStream'])
    ->middleware(['signed', 'throttle:60,1'])
    ->name('api.v1.project-invoices.pdf.stream');

Route::middleware(['agent.auth', 'throttle:120,1'])->group(function (): void {
    // Produk & Stok
    Route::get('/products', [ProductController::class, 'index'])->name('api.v1.products.index');
    Route::get('/products/{id}', [ProductController::class, 'show'])->name('api.v1.products.show');

    // Customer & Order
    Route::get('/orders', [OrderController::class, 'index'])->name('api.v1.orders.index');
    Route::post('/orders', [OrderController::class, 'store'])->name('api.v1.orders.store');
    Route::get('/orders/{identifier}', [OrderController::class, 'show'])->name('api.v1.orders.show');

    // Unified & Store Invoices (CRUD + Status + PDF)
    Route::get('/invoices', [InvoiceController::class, 'index'])->name('api.v1.invoices.index');
    Route::post('/invoices', [InvoiceController::class, 'store'])->name('api.v1.invoices.store');
    Route::get('/invoices/{id}/pdf', [InvoiceController::class, 'pdf'])->name('api.v1.invoices.pdf');
    Route::patch('/invoices/{identifier}/status', [InvoiceController::class, 'updateStatus'])->name('api.v1.invoices.status');
    Route::get('/invoices/{identifier}', [InvoiceController::class, 'show'])->name('api.v1.invoices.show');
    Route::match(['put', 'patch'], '/invoices/{identifier}', [InvoiceController::class, 'update'])->name('api.v1.invoices.update');
    Route::delete('/invoices/{identifier}', [InvoiceController::class, 'destroy'])->name('api.v1.invoices.destroy');

    // Keetech Project Invoices (/admin/project-invoices) Full CRUD + Status + PDF
    Route::get('/project-invoices', [ProjectInvoiceController::class, 'index'])->name('api.v1.project-invoices.index');
    Route::post('/project-invoices', [ProjectInvoiceController::class, 'store'])->name('api.v1.project-invoices.store');
    Route::get('/project-invoices/{identifier}/pdf', [ProjectInvoiceController::class, 'pdf'])->name('api.v1.project-invoices.pdf');
    Route::patch('/project-invoices/{identifier}/status', [ProjectInvoiceController::class, 'updateStatus'])->name('api.v1.project-invoices.status');
    Route::get('/project-invoices/{identifier}', [ProjectInvoiceController::class, 'show'])->name('api.v1.project-invoices.show');
    Route::match(['put', 'patch'], '/project-invoices/{identifier}', [ProjectInvoiceController::class, 'update'])->name('api.v1.project-invoices.update');
    Route::delete('/project-invoices/{identifier}', [ProjectInvoiceController::class, 'destroy'])->name('api.v1.project-invoices.destroy');

    // Quotations
    Route::get('/quotations', [InvoiceController::class, 'quotations'])->name('api.v1.quotations.index');

    // Model Context Protocol (MCP)
    Route::post('/mcp', [McpController::class, 'handle'])->name('api.v1.mcp.handle');
    Route::get('/mcp/tools', [McpController::class, 'tools'])->name('api.v1.mcp.tools');
    Route::post('/mcp/tools/{tool}', [McpController::class, 'callTool'])->name('api.v1.mcp.tools.call');
});
