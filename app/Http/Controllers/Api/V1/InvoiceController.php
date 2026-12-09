<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Invoice;
use App\Models\Quotation;
use App\Services\AgentApiService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class InvoiceController extends ApiController
{
    public function __construct(private readonly AgentApiService $agentApi) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->only(['status', 'q', 'per_page']);
        $paginator = $this->agentApi->listInvoices($filters);

        $items = collect($paginator->items())
            ->map(fn (Invoice $invoice): array => $this->agentApi->formatInvoice($invoice))
            ->values()
            ->all();

        return $this->paginatedResponse(
            paginator: $paginator,
            items: $items,
            message: 'Invoices retrieved successfully.',
            extraMeta: [
                'filters' => [
                    'status' => $request->query('status'),
                    'q' => $request->query('q'),
                ],
            ],
        );
    }

    public function show(string $identifier): JsonResponse
    {
        $invoice = $this->agentApi->getInvoiceDetail($identifier);

        return $this->successResponse(
            data: $this->agentApi->formatInvoice($invoice),
            message: 'Invoice detail retrieved successfully.',
        );
    }

    public function store(Request $request): JsonResponse
    {
        $invoice = $this->agentApi->createInvoice($request->all());

        return $this->successResponse(
            data: $this->agentApi->formatInvoice($invoice),
            message: 'Invoice created successfully.',
            status: 201,
        );
    }

    public function pdf(Request $request, string $id): JsonResponse|Response
    {
        $invoice = $this->agentApi->getInvoiceDetail($id);
        $wantsBinaryPdf = $request->boolean('stream')
            || $request->boolean('download')
            || str_contains((string) $request->header('Accept'), 'application/pdf');

        if ($wantsBinaryPdf) {
            return $this->renderPdfResponse($invoice, $request->boolean('download'));
        }

        $ttlMinutes = 60;
        $signedUrl = $this->agentApi->generateInvoicePdfUrl($invoice, $ttlMinutes);

        return $this->successResponse(
            data: [
                'invoice_id' => $invoice->id,
                'code' => $invoice->code,
                'filename' => $invoice->code.'.pdf',
                'download_url' => $signedUrl,
                'stream_endpoint' => route('api.v1.invoices.pdf', ['id' => $invoice->id, 'stream' => 1]),
            ],
            message: 'Invoice PDF URL generated successfully.',
            meta: [
                'expires_in_minutes' => $ttlMinutes,
            ],
        );
    }

    public function signedStream(Request $request, Invoice $invoice): Response
    {
        return $this->renderPdfResponse($invoice, $request->boolean('download'));
    }

    public function quotations(Request $request): JsonResponse
    {
        $filters = $request->only(['status', 'q', 'per_page']);
        $paginator = $this->agentApi->listQuotations($filters);

        $items = collect($paginator->items())
            ->map(fn (Quotation $quotation): array => $this->agentApi->formatQuotation($quotation))
            ->values()
            ->all();

        return $this->paginatedResponse(
            paginator: $paginator,
            items: $items,
            message: 'Quotations retrieved successfully.',
            extraMeta: [
                'filters' => [
                    'status' => $request->query('status'),
                    'q' => $request->query('q'),
                ],
            ],
        );
    }

    private function renderPdfResponse(Invoice $invoice, bool $download): Response
    {
        $invoice->load(['order.items', 'items', 'customer', 'payments']);

        $pdf = Pdf::loadView('pdf.invoice', ['invoice' => $invoice])->setPaper('a4');
        $filename = $invoice->code.'.pdf';

        return $download ? $pdf->download($filename) : $pdf->stream($filename);
    }
}
