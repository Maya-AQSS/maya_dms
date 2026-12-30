<?php

declare(strict_types=1);

namespace App\Services;

use App\DTOs\Documents\BlockDisplayDto;
use App\DTOs\Documents\DocumentCopyDto;
use App\Repositories\Contracts\ThemeRepositoryInterface;
use App\Services\Concerns\BlockRenderSupport;
use App\Services\Contracts\DocumentRenderServiceInterface;
use Illuminate\Support\Facades\View;

/**
 * Resuelve theme + bloques de un documento y produce HTML themed. El mismo
 * HTML alimenta el preview de navegador y el export PDF (WeasyPrint).
 *
 * Los bloques salen de {@see DocumentBlockService::copyForRender()}, la misma
 * fuente que los que muestra la API.
 */
class DocumentRenderService implements DocumentRenderServiceInterface
{
    use BlockRenderSupport;

    public function __construct(
        private readonly DocumentBlockService $documentBlockService,
        private readonly TocBuilderService $tocBuilder,
        private readonly CoverRenderService $coverRenderer,
        private readonly ThemeRepositoryInterface $themeRepository,
    ) {}

    protected function themeRepository(): ThemeRepositoryInterface
    {
        return $this->themeRepository;
    }

    public function renderHtml(string $documentId, bool $previewMode = false): string
    {
        return $this->assembleHtml($documentId, $this->documentBlockService->copyForRender($documentId), $previewMode);
    }

    public function renderHtmlForVersion(string $documentId, array $snapshotData, bool $previewMode = false): string
    {
        return $this->assembleHtml(
            $documentId,
            $this->documentBlockService->copyForRender($documentId, $snapshotData),
            $previewMode,
        );
    }

    private function assembleHtml(string $documentId, DocumentCopyDto $copy, bool $previewMode): string
    {
        $theme = $this->resolveTheme($copy->themeId);
        $lang = $theme['accessibility']['language'] ?? 'es';
        $defaultThemeId = (string) $copy->themeId;

        // Temas distintos del por-defecto referenciados por bloques (override por bloque).
        $scopedThemes = $this->resolveScopedBlockThemes(
            array_map(static fn (BlockDisplayDto $block): array => [
                'theme_id' => $block->theme_id,
                'apply_theme' => $block->apply_theme,
            ], $copy->blocks),
            $defaultThemeId,
        );

        $blockHtmlParts = array_map(
            fn (BlockDisplayDto $block): string => $this->renderBlock($block, $defaultThemeId, $previewMode, $lang),
            $copy->blocks,
        );
        $body = $this->tocBuilder->build(implode("\n", $blockHtmlParts), $this->blocksMeta($copy->blocks));

        return View::make('documents.render', [
            'document' => [
                'id' => $documentId,
                'title' => $copy->title !== '' ? $copy->title : 'Document title not found',
                'subject' => $copy->description ?? 'Description not found',
                'lang' => $lang,
                'body_html' => $body,
            ],
            'theme' => $theme,
            'scoped_themes' => $scopedThemes,
            'preview_mode' => $previewMode,
        ])->render();
    }

    /**
     * Extrae el mapa de valores de placeholders del `content` de un bloque de
     * documento (formato { kind:'cover-fill', values:{key:texto} }).
     *
     * @return array<string, string>
     */
    private function coverValues(mixed $content): array
    {
        if (! is_array($content)) {
            return [];
        }
        $values = $content['values'] ?? null;
        if (! is_array($values)) {
            return [];
        }
        $out = [];
        foreach ($values as $key => $value) {
            if (is_string($key) && (is_string($value) || is_numeric($value))) {
                $out[$key] = (string) $value;
            }
        }

        return $out;
    }

    /**
     * Cada bloque se envuelve en un `<section>` con `data-block-id`/`data-block-type`
     * para poder aplicar reglas de maquetación (salto de página, tema por bloque).
     * `page_break_after` fuerza que el bloque siguiente empiece en una página nueva
     * en el PDF.
     */
    private function renderBlock(BlockDisplayDto $block, string $defaultThemeId, bool $previewMode, string $lang): string
    {
        $type = $block->block_type;
        $inner = '';
        if ($type === 'cover') {
            // Portada: geometría de la plantilla + valores del documento.
            $geometry = is_array($block->default_content) ? $block->default_content : [];
            $inner = $this->coverRenderer->renderInner($geometry, $this->coverValues($block->content), $previewMode, $lang);
        } elseif ($type === 'index') {
            // Bloque índice: sólo el título; el TOC lo inyecta TocBuilderService.
            $title = (string) $block->title;
            if ($title !== '') {
                $inner = '<h2>'.e($title).'</h2>';
            }
        } elseif ($type !== 'blank') {
            // El título del bloque NO se imprime en el PDF: es metadato (el
            // nombre que ve el redactor), y el contenido ya trae sus propios
            // encabezados. Imprimirlo duplicaba cada cabecera. El índice se
            // construye con los encabezados internos del contenido.
            //
            // El redactor puede dejar el bloque sin rellenar (content vacío):
            // se cae al contenido por defecto de la plantilla, igual que el
            // preview de edición (`blockContentForPreview`).
            $content = $block->content;
            if (! is_array($content) || count($content) === 0) {
                $content = is_array($block->default_content) ? $block->default_content : $content;
            }
            if (is_array($content) && count($content) > 0) {
                $inner = $this->renderTiptapContent($content);
            } elseif (is_string($content) && $content !== '') {
                // Backwards-compat: algún seed legacy guardaba string en lugar de array.
                $inner = '<p>'.e($content).'</p>';
            } else {
                $inner = '<p><em>—</em></p>';
            }
        }

        // Ancla estable para el índice: usa el id del bloque de PLANTILLA
        // (el índice referencia bloques de plantilla; coincide con el preview
        // de plantilla y con la config guardada).
        return $this->wrapBlockSection(
            $this->blockSectionClasses($type, $block->page_break_after, $block->apply_theme),
            $block->template_block_id,
            (string) $block->document_block_id,
            $type,
            $this->effectiveThemeId($block->theme_id, $block->apply_theme, $defaultThemeId),
            $block->page_break_after,
            $inner,
        );
    }

    /**
     * Metadata ordenada de bloques para el índice (TocBuilderService).
     *
     * @param  list<BlockDisplayDto>  $blocks
     * @return list<array{id: string, title: string, block_type: string, index_config: array<string,mixed>|null}>
     */
    private function blocksMeta(array $blocks): array
    {
        return array_map(static function (BlockDisplayDto $block): array {
            // El índice usa la config guardada en el DOCUMENTO (selección del
            // redactor) si existe; si no, la config por defecto de la plantilla.
            $indexConfig = is_array($block->content) ? $block->content : $block->default_content;

            return [
                'id' => $block->template_block_id,
                'title' => (string) $block->title,
                'block_type' => $block->block_type,
                'index_config' => $block->block_type === 'index' && is_array($indexConfig) ? $indexConfig : null,
            ];
        }, $blocks);
    }
}
