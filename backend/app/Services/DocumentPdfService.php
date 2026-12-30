<?php

declare(strict_types=1);

namespace App\Services;

use App\Services\Contracts\DocumentPdfServiceInterface;
use App\Services\Contracts\DocumentRenderServiceInterface;
use App\Services\Contracts\DocumentServiceInterface;
use App\Support\WeasyPrintRunner;

/**
 * Genera PDF/UA-1 tagged usando el binario WeasyPrint instalado en el container
 * (apk + pip — ver maya_dms/backend/Dockerfile). El HTML lo produce
 * DocumentRenderService, lo que garantiza que el preview de navegador y el PDF
 * comparten exactamente el mismo Blade + CSS.
 *
 * En vez de depender de spatie/laravel-pdf, shelleamos directamente. Razones:
 *   - Una sola invocación de proceso, sin layer de Spatie que no aporta valor
 *     dado que sólo usamos un driver.
 *   - Control directo sobre el flag --pdf-variant pdf/ua-1 (requisito legal).
 *   - Cero deps composer nuevas. Si más adelante se quiere multi-driver
 *     (Browsershot/Gotenberg para casos no archivísticos), migrar a Spatie.
 *
 * Los PDFs se generan bajo demanda (efímero, en memoria), igual que templates
 * y themes. No se persisten en disco.
 */
class DocumentPdfService implements DocumentPdfServiceInterface
{
    /** Timeout duro del proceso WeasyPrint, segundos. */
    private const PROCESS_TIMEOUT = 60;

    public function __construct(
        private readonly DocumentRenderServiceInterface $renderer,
        private readonly DocumentServiceInterface $documentService,
        private readonly WeasyPrintRunner $runner,
    ) {}

    public function generateBytes(string $documentId, ?string $versionId = null): string
    {
        // El detalle ya reconstruye `snapshot_data.blocks` (capas + fallback al JSON)
        // para filas en entity_versions y document_versions.
        $html = $versionId === null
            ? $this->renderer->renderHtml($documentId)
            : $this->renderer->renderHtmlForVersion(
                $documentId,
                $this->documentService->findDocumentVersionDetailOrFail($documentId, $versionId)->snapshotData,
            );

        // `weasyprint - -` lee el HTML por stdin y escribe el PDF por stdout:
        // generación SÍNCRONA en memoria, sin tocar disco.
        return $this->runner->run($html, self::PROCESS_TIMEOUT, '-', 'para documento '.$documentId);
    }
}
