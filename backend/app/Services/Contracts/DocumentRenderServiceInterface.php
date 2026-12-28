<?php

declare(strict_types=1);

namespace App\Services\Contracts;

interface DocumentRenderServiceInterface
{
    /**
     * Devuelve el HTML completo de un documento aplicando su theme (a través
     * de la plantilla anclada). Pensado para preview en navegador y para ser
     * pasado a WeasyPrint sin transformación adicional.
     *
     * @param  bool  $previewMode  Si true, el Blade carga paged.js para
     *                             simular CSS Paged Media en el navegador.
     *                             Para WeasyPrint debe quedar false (paged.js
     *                             confunde el motor y no es necesario).
     *
     * Lanza NotFoundHttpException si el documento no existe o no es visible.
     */
    public function renderHtml(string $documentId, bool $previewMode = false): string;

    /**
     * HTML de una versión publicada: título y bloques del snapshot sobre la versión
     * de plantilla que usaba. Nada sale de la copia de trabajo.
     *
     * @param  array<string, mixed>  $snapshotData  Snapshot completo de la versión (`document`, `blocks`).
     */
    public function renderHtmlForVersion(string $documentId, array $snapshotData, bool $previewMode = false): string;
}
