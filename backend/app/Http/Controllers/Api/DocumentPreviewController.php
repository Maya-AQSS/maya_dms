<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Contracts\DocumentRenderServiceInterface;
use App\Services\Contracts\DocumentServiceInterface;
use App\Support\PreviewHeaders;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * Devuelve el HTML themed del documento. Sirve tanto como vista previa en
 * navegador como base para WeasyPrint en Phase 4 (mismo HTML).
 */
class DocumentPreviewController extends Controller
{
    public function __construct(
        private readonly DocumentServiceInterface $documentService,
        private readonly DocumentRenderServiceInterface $renderer,
    ) {}

    public function show(string $document): Response
    {
        $model = $this->documentService->findModelOrFailWithoutUserAccess($document);

        if (! Gate::forUser(request()->user())->allows('view', $model)) {
            abort(404);
        }

        // previewMode = true → el Blade carga paged.js para paginación A4 en
        // el navegador. El export PDF (DocumentPdfService) sigue invocando
        // `renderHtml($id)` sin flag → false por defecto.
        $published = $this->documentService->publishedVersionServedTo(request()->user(), $model);
        $html = $published === null
            ? $this->renderer->renderHtml($document, previewMode: true)
            : $this->renderer->renderHtmlForVersion($document, $published->snapshot_data, previewMode: true);

        return response($html, 200, PreviewHeaders::forHtml());
    }
}
