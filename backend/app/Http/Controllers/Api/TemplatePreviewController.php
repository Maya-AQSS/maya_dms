<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Contracts\TemplatePdfServiceInterface;
use App\Services\Contracts\TemplateRenderServiceInterface;
use App\Services\Contracts\TemplateServiceInterface;
use App\Support\PreviewHeaders;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * Devuelve el HTML themed de una plantilla. Construye un "preview document"
 * sintético a partir de los `default_content` de los template_blocks y lo
 * renderiza con el mismo Blade que usan los documentos reales — el theme
 * asignado a la plantilla se aplica idénticamente.
 */
class TemplatePreviewController extends Controller
{
    public function __construct(
        private readonly TemplateRenderServiceInterface $renderer,
        private readonly TemplateServiceInterface $templateService,
        private readonly TemplatePdfServiceInterface $pdf,
    ) {}

    public function show(string $template): Response
    {
        // La policy ya gobierna quién puede ver la plantilla; usamos service/repository
        // sin global scopes para que la policy decida (no el catálogo).
        $model = $this->templateService->findOrFailWithoutCatalogScope($template);
        if (! Gate::forUser(request()->user())->allows('view', $model)) {
            abort(404);
        }

        $published = $this->templateService->publishedVersionServedTo(request()->user(), $model);
        $html = $published === null
            ? $this->renderer->renderHtml($template, previewMode: true)
            : $this->renderer->renderHtmlForVersion($template, (string) $published->id, previewMode: true);

        return response($html, 200, PreviewHeaders::forHtml());
    }

    /**
     * GET /api/v1/templates/{template}/pdf
     * Genera y descarga el PDF/UA de la plantilla de forma SÍNCRONA (WeasyPrint a
     * memoria, mismo patrón que el PDF de muestra de themes).
     */
    public function pdf(string $template): Response
    {
        $model = $this->templateService->findOrFailWithoutCatalogScope($template);
        if (! Gate::forUser(request()->user())->allows('view', $model)) {
            abort(404);
        }

        $published = $this->templateService->publishedVersionServedTo(request()->user(), $model);
        $bytes = $published === null
            ? $this->pdf->generateSample($template)
            : $this->pdf->generateForVersion($template, (string) $published->id);
        $name = $published === null ? $model->name : data_get($published->snapshot_data, 'template.name');
        $filename = (string) preg_replace('/[^A-Za-z0-9_.-]/', '_', (string) ($name ?? 'plantilla')).'.pdf';

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
