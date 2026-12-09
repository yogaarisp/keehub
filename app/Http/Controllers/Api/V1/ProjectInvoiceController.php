<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\ProjectInvoice;
use App\Services\AgentInvoiceService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class ProjectInvoiceController extends ApiController
{
    public function __construct(private readonly AgentInvoiceService $invoiceService) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->only(['status', 'project_type', 'q', 'per_page']);
        $paginator = $this->invoiceService->listProjectInvoices($filters);

        $items = collect($paginator->items())
            ->map(fn (ProjectInvoice $invoice): array => $this->invoiceService->formatProjectInvoice($invoice))
            ->values()
            ->all();

        return $this->paginatedResponse(
            paginator: $paginator,
            items: $items,
            message: 'Project invoices retrieved successfully.',
            extraMeta: [
                'filters' => [
                    'status' => $request->query('status'),
                    'project_type' => $request->query('project_type'),
                    'q' => $request->query('q'),
                ],
            ],
        );
    }

    public function show(string $identifier): JsonResponse
    {
        $projectInvoice = $this->invoiceService->getProjectInvoiceDetail($identifier);

        return $this->successResponse(
            data: $this->invoiceService->formatProjectInvoice($projectInvoice),
            message: 'Project invoice detail retrieved successfully.',
        );
    }

    public function store(Request $request): JsonResponse
    {
        $projectInvoice = $this->invoiceService->createProjectInvoice($request->all());

        return $this->successResponse(
            data: $this->invoiceService->formatProjectInvoice($projectInvoice),
            message: 'Project invoice created successfully.',
            status: 201,
        );
    }

    public function update(Request $request, string $identifier): JsonResponse
    {
        $projectInvoice = $this->invoiceService->updateProjectInvoice($identifier, $request->all());

        return $this->successResponse(
            data: $this->invoiceService->formatProjectInvoice($projectInvoice),
            message: 'Project invoice updated successfully.',
        );
    }

    public function updateStatus(Request $request, string $identifier): JsonResponse
    {
        $projectInvoice = $this->invoiceService->updateProjectInvoiceStatus($identifier, $request->all());

        return $this->successResponse(
            data: $this->invoiceService->formatProjectInvoice($projectInvoice),
            message: 'Project invoice status updated successfully.',
        );
    }

    public function destroy(string $identifier): JsonResponse
    {
        $deleted = $this->invoiceService->deleteProjectInvoice($identifier);

        return $this->successResponse(
            data: $deleted,
            message: 'Project invoice deleted successfully.',
        );
    }

    public function pdf(Request $request, string $identifier): JsonResponse|Response
    {
        $projectInvoice = $this->invoiceService->getProjectInvoiceDetail($identifier);
        $wantsBinaryPdf = $request->boolean('stream')
            || $request->boolean('download')
            || str_contains((string) $request->header('Accept'), 'application/pdf');

        if ($wantsBinaryPdf) {
            return $this->renderPdfResponse($projectInvoice, $request->boolean('download'));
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

    public function signedStream(Request $request, ProjectInvoice $projectInvoice): Response
    {
        return $this->renderPdfResponse($projectInvoice, $request->boolean('download'));
    }

    private function renderPdfResponse(ProjectInvoice $projectInvoice, bool $download): Response
    {
        $projectInvoice->load(['items', 'customer']);

        $pdf = Pdf::loadView('pdf.keetech-project-invoice', ['invoice' => $projectInvoice])->setPaper('a4');
        $filename = $projectInvoice->code.'.pdf';

        return $download ? $pdf->download($filename) : $pdf->stream($filename);
    }
}
