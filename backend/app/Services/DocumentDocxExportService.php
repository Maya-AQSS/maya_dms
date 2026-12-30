<?php

declare(strict_types=1);

namespace App\Services;

use App\Services\Contracts\DocumentExportServiceInterface;
use App\Support\MediaBaseUrls;
use Maya\Editor\Renderers\TiptapHtmlRenderer;
use Maya\Editor\Support\DocxExporter;

/**
 * Handles DOCX export: renders document blocks from TipTap JSON to HTML and packages as .docx.
 *
 * The export logic (JSON decode, TipTap validation, HTML rendering) is encapsulated here,
 * allowing the controller to remain thin and focused on HTTP concerns.
 */
class DocumentDocxExportService
{
    /** Los que sabe incrustar PhpWord. */
    private const DOCX_IMAGE = '#^data:image/(png|jpeg|gif);base64,#';

    public function __construct(
        private readonly DocumentBlockService $documentBlockService,
        private readonly DocumentExportServiceInterface $exportService,
        private readonly MediaInliner $mediaInliner,
    ) {}

    /**
     * Exports a document's blocks as HTML-based .docx file.
     *
     * @param  array<string, mixed>|null  $snapshotData  Versión publicada que se exporta; null = copia de trabajo.
     * @return array<string, mixed> Array with keys: 'bin', 'filename'
     *                              - bin: binary content of the .docx file
     *                              - filename: suggested filename for download
     */
    public function exportToDocx(string $documentId, ?array $snapshotData = null): array
    {
        $copy = $this->documentBlockService->copyForRender($documentId, $snapshotData);

        $htmlParts = [];
        foreach ($copy->blocks as $block) {
            $payload = $block->content;
            if ($payload === null) {
                continue;
            }
            $doc = is_string($payload) ? json_decode($payload, true) : (array) $payload;
            if (! is_array($doc)) {
                continue;
            }
            // El editor persiste el contenido editado como LISTA PELADA de nodos
            // (`[ {...}, {...} ]`), no como documento completo `{type:doc}`.
            // `renderDoc()` exige `type === 'doc'` y devolvería vacío para la
            // lista pelada (los bloques editados desaparecían del DOCX), así que
            // derivamos a `renderNodes()` cuando el payload es una lista.
            $htmlParts[] = array_is_list($doc)
                ? TiptapHtmlRenderer::renderNodes($doc, MediaBaseUrls::all())
                : TiptapHtmlRenderer::renderDoc($doc, MediaBaseUrls::all());
        }

        return [
            'bin' => DocxExporter::export(
                $this->withOwnImagesOnly(implode("\n", array_filter($htmlParts))),
                $copy->title !== '' ? $copy->title : 'Document',
            ),
            'filename' => $this->exportService->sanitizeFilename($copy->title !== '' ? $copy->title : 'document').'.docx',
        ];
    }

    /**
     * Las imágenes subidas a la app van incrustadas; las demás quedan como enlace o con su
     * texto alternativo, para que al generar el fichero no se lea nada del servidor ni de la red.
     */
    private function withOwnImagesOnly(string $html): string
    {
        return (string) preg_replace_callback('/<img\b[^>]*>/i', function (array $match): string {
            preg_match('/\ssrc="([^"]*+)"/i', $match[0], $src);
            preg_match('/\salt="([^"]*+)"/i', $match[0], $alt);
            $src = $src[1] ?? '';
            $alt = $alt[1] ?? '';

            $image = $this->mediaInliner->dataUri($src) ?? $src;
            if (preg_match(self::DOCX_IMAGE, $image) === 1) {
                return '<img src="'.$image.'" alt="'.$alt.'"/>';
            }

            return preg_match('#^https?://#i', $src) === 1
                ? '<a href="'.$src.'">'.($alt !== '' ? $alt : $src).'</a>'
                : $alt;
        }, $html);
    }
}
