<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Invoice;
use App\Models\ProjectInvoice;
use App\Models\Quotation;
use App\Services\AgentApiService;
use App\Services\AgentInvoiceService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class InvoiceController extends ApiController
{
    public function __construct(
        private readonly AgentApiService $agentApi,
        private readonly AgentInvoiceService $invoiceService,
    ) {}

    /**
     * List invoices across all sources (Store INV-..., Project INV-KTC-..., Service INV-SVC-...) by default,
     * filterable via ?source=all|store|project|service.
     */
    public function index(Request $request): JsonResponse
    {
        $filters = $request->only(['source', 'invoice_type', 'status', 'project_type', 'q', 'page', 'per_page']);
        $result = $this->invoiceService->listUnifiedInvoices($filters);

        return $this->successResponse(
            data: $result['items'],
            message: 'Invoices retrieved successfully.',
            meta: array_merge($result['pagination'], [
                'summary' => $result['summary'],
                'filters' => [
                    'source' => $request->query('source', 'all'),
                    'status' => $request->query('status'),
                    'q' => $request->query('q'),
                ],
            ]),
        );
    }

    public function show(Request $request, string $identifier): JsonResponse
    {
        $formatted = $this->invoiceService->findAnyInvoiceFormatted(
            $identifier,
            $request->query('source') ?? $request->query('invoice_type')
        );

        return $this->successResponse(
            data: $formatted,
            message: 'Invoice detail retrieved successfully.',
        );
    }

    public function store(Request $request): JsonResponse
    {
        $payload = $request->all();
        $isProject = $this->invoiceService->isProjectTarget(
            null,
            $payload['invoice_type'] ?? $payload['source'] ?? (! empty($payload['project_name']) ? 'project' : null)
        );

        if ($isProject) {
            $projectInvoice = $this->invoiceService->createProjectInvoice($payload);

            return $this->successResponse(
                data: $this->invoiceService->formatProjectInvoice($projectInvoice),
                message: 'Project invoice created successfully.',
                status: 201,
            );
        }

        $invoice = $this->agentApi->createInvoice($payload);

        return $this->successResponse(
            data: $this->invoiceService->formatStoreInvoiceUnified($invoice),
            message: 'Invoice created successfully.',
            status: 201,
        );
    }

    public function update(Request $request, string $identifier): JsonResponse
    {
        $explicitType = $request->input('invoice_type') ?? $request->query('source');

        if ($this->invoiceService->isProjectTarget($identifier, $explicitType)) {
            $projectInvoice = $this->invoiceService->updateProjectInvoice($identifier, $request->all());

            return $this->successResponse(
                data: $this->invoiceService->formatProjectInvoice($projectInvoice),
                message: 'Project invoice updated successfully.',
            );
        }

        $invoice = $this->invoiceService->updateStoreInvoice($identifier, $request->all());

        return $this->successResponse(
            data: $this->invoiceService->formatStoreInvoiceUnified($invoice),
            message: 'Invoice updated successfully.',
        );
    }

    public function updateStatus(Request $request, string $identifier): JsonResponse
    {
        $explicitType = $request->input('invoice_type') ?? $request->query('source');

        if ($this->invoiceService->isProjectTarget($identifier, $explicitType)) {
            $projectInvoice = $this->invoiceService->updateProjectInvoiceStatus($identifier, $request->all());

            return $this->successResponse(
                data: $this->invoiceService->formatProjectInvoice($projectInvoice),
                message: 'Project invoice status updated successfully.',
            );
        }

        $invoice = $this->invoiceService->updateStoreInvoiceStatus($identifier, $request->all());

        return $this->successResponse(
            data: $this->invoiceService->formatStoreInvoiceUnified($invoice),
            message: 'Invoice status updated successfully.',
        );
    }

    public function destroy(Request $request, string $identifier): JsonResponse
    {
        $explicitType = $request->input('invoice_type') ?? $request->query('source');

        if ($this->invoiceService->isProjectTarget($identifier, $explicitType)) {
            $deleted = $this->invoiceService->deleteProjectInvoice($identifier);

            return $this->successResponse(
                data: $deleted,
                message: 'Project invoice deleted successfully.',
            );
        }

        $deleted = $this->invoiceService->deleteStoreInvoice(
            $identifier,
            $request->boolean('cancel_order', true)
        );

        return $this->successResponse(
            data: $deleted,
            message: 'Invoice deleted successfully.',
        );
    }

    public function pdf(Request $request, string $id): JsonResponse|Response
    {
        $explicitType = $request->query('source') ?? $request->query('invoice_type');
        $wantsBinaryPdf = $request->boolean('stream')
            || $request->boolean('download')
            || str_contains((string) $request->header('Accept'), 'application/pdf');

        if ($this->invoiceService->isProjectTarget($id, $explicitType)) {
            $projectInvoice = $this->invoiceService->getProjectInvoiceDetail($id);
            if ($wantsBinaryPdf) {
                return $this->renderProjectPdfResponse($projectInvoice, $request->boolean('download'));
            }

            $ttlMinutes = 60;

            return $this->successResponse(
                data: [
                    'invoice_id' => $projectInvoice->id,
                    'invoice_type' => 'project',
                    'code' => $projectInvoice->code,
                    'filename' => $projectInvoice->code.'.pdf',
                    'public_pdf_url' => route('project-invoice.public.pdf', $projectInvoice),
                    'download_url' => $this->invoiceService->generateProjectInvoiceSignedPdfUrl($projectInvoice, $ttlMinutes),
                    'stream_endpoint' => route('api.v1.project-invoices.pdf', ['identifier' => $projectInvoice->id, 'stream' => 1]),
                ],
                message: 'Project invoice PDF URL generated successfully.',
                meta: [
                    'expires_in_minutes' => $ttlMinutes,
                ],
            );
        }

        $invoice = $this->agentApi->getInvoiceDetail($id);

        if ($wantsBinaryPdf) {
            return $this->renderStorePdfResponse($invoice, $request->boolean('download'));
        }

        $ttlMinutes = 60;
        $signedUrl = $this->agentApi->generateInvoicePdfUrl($invoice, $ttlMinutes);

        return $this->successResponse(
            data: [
                'invoice_id' => $invoice->id,
                'invoice_type' => 'store',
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
        return $this->renderStorePdfResponse($invoice, $request->boolean('download'));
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

    private function renderStorePdfResponse(Invoice $invoice, bool $download): Response
    {
        $invoice->load(['order.items', 'items', 'customer', 'payments']);

        $pdf = Pdf::loadView('pdf.invoice', ['invoice' => $invoice])->setPaper('a4');
        $filename = $invoice->code.'.pdf';

        return $download ? $pdf->download($filename) : $pdf->stream($filename);
    }

    private function renderProjectPdfResponse(ProjectInvoice $projectInvoice, bool $download): Response
    {
        $projectInvoice->load(['items', 'customer']);

        $pdf = Pdf::loadView('pdf.keetech-project-invoice', ['invoice' => $projectInvoice])->setPaper('a4');
        $filename = $projectInvoice->code.'.pdf';

        return $download ? $pdf->download($filename) : $pdf->stream($filename);
    }
}
