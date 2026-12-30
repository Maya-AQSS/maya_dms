<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\DTOs\Versioning\DocumentVersionDetailDto;
use App\Events\DocumentDownloaded;
use App\Http\Controllers\Controller;
use App\Models\Document;
use App\Repositories\Contracts\DocumentRepositoryInterface;
use App\Services\Contracts\DocumentExportServiceInterface;
use App\Services\Contracts\DocumentPdfServiceInterface;
use App\Services\Contracts\DocumentServiceInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

class DocumentExportController extends Controller
{
    public function __construct(
        private readonly DocumentRepositoryInterface $documentRepository,
        private readonly DocumentExportServiceInterface $exportService,
        private readonly DocumentServiceInterface $documentService,
        private readonly DocumentPdfServiceInterface $pdfService,
    ) {}

    /**
     * GET /api/v1/documents/{document}/pdf
     * Genera y descarga el PDF/UA del documento de forma SÍNCRONA (WeasyPrint a
     * memoria, mismo patrón que el PDF de muestra de themes): sin cola ni polling.
     */
    public function download(Request $request, string $document): Response
    {
        $model = $this->documentRepository->findOrFail($document);
        $this->authorize('view', $model);

        $published = $this->documentService->publishedVersionServedTo($request->user(), $model);
        $bytes = $this->pdfService->generateBytes($document, $published?->id);
        $this->recordDownload($request, $document, $published?->id, $published?->version_number);

        $title = $published !== null ? data_get($published->snapshot_data, 'document.title') : $model->title;
        $filename = $this->exportService->sanitizeFilename((string) ($title ?? 'documento')).'.pdf';

        return $this->pdfResponse($bytes, $filename);
    }

    /**
     * GET /api/v1/documents/{document}/versions/{version}/pdf
     * Genera y descarga el PDF de una versión histórica (snapshot congelado) de
     * forma SÍNCRONA. Gate viewHistory + validación de pertenencia de la versión.
     */
    public function downloadVersion(Request $request, string $document, string $version): Response
    {
        $this->resolveDocumentForHistory($document);
        $detail = $this->assertVersionBelongs($document, $version);

        $bytes = $this->pdfService->generateBytes($document, $version);

        $this->recordDownload($request, $document, $version, $detail->versionNumber);

        $base = $this->exportService->sanitizeFilename((string) (data_get($detail->snapshotData, 'document.title') ?? 'documento'));
        $filename = $base.'_v'.$detail->versionNumber.'.pdf';

        return $this->pdfResponse($bytes, $filename);
    }

    /**
     * Resuelve el documento aplicando el mismo patrón que DocumentVersionController:
     * acceso normal o, para documentos publicados por otros, acceso por snapshot
     * publicado; siempre tras superar el gate `viewHistory`.
     */
    private function resolveDocumentForHistory(string $document): Document
    {
        $doc = $this->documentService->resolveDocumentWithPublishedFallback($document);

        if (! Gate::forUser(Auth::user())->allows('viewHistory', $doc)) {
            abort(404);
        }

        return $doc;
    }

    /**
     * Valida que la versión pertenece al documento (lanza 404 si no) y devuelve
     * su detalle resuelto.
     */
    private function assertVersionBelongs(string $document, string $version): DocumentVersionDetailDto
    {
        return $this->documentService->findDocumentVersionDetailOrFail($document, $version);
    }

    private function pdfResponse(string $bytes, string $filename): Response
    {
        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function recordDownload(
        Request $request,
        string $documentId,
        ?string $versionId = null,
        ?int $versionNumber = null,
    ): void {
        DocumentDownloaded::dispatch(
            $documentId,
            (string) $request->user()?->getAuthIdentifier(),
            'pdf',
            $versionId,
            $versionNumber,
            $request->ip(),
            $request->userAgent(),
        );
    }
}
