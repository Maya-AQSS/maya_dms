<?php

declare(strict_types=1);

namespace App\Services;

use App\DTOs\Templates\TemplateRenderDto;
use App\Models\Template;
use App\Repositories\Contracts\EntityVersionRepositoryInterface;
use App\Repositories\Contracts\TemplateRepositoryInterface;
use App\Repositories\Contracts\ThemeRepositoryInterface;
use App\Services\Concerns\BlockRenderSupport;
use App\Services\Contracts\TemplateRenderServiceInterface;
use Illuminate\Support\Facades\View;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Genera el HTML themed de una plantilla para mostrar cómo se verá un
 * documento creado a partir de ella. Reusa el mismo Blade `documents.render`
 * para que la fidelidad sea total: misma paleta, tipografía, layout y CSS
 * Paged Media — el único cambio es que el cuerpo se construye a partir de
 * los `default_content` de los `template_blocks` (no de un documento real).
 */
class TemplateRenderService implements TemplateRenderServiceInterface
{
    use BlockRenderSupport;

    public function __construct(
        private readonly TemplateRepositoryInterface $templateRepository,
        private readonly ThemeRepositoryInterface $themeRepository,
        private readonly TocBuilderService $tocBuilder,
        private readonly CoverRenderService $coverRenderer,
        private readonly TemplateVersionBlockLayerResolver $blockLayerResolver,
        private readonly EntityVersionRepositoryInterface $entityVersionRepository,
    ) {}

    protected function themeRepository(): ThemeRepositoryInterface
    {
        return $this->themeRepository;
    }

    public function renderHtml(string $templateId, bool $previewMode = false): string
    {
        $template = $this->templateRepository->findForRenderingWithoutCatalogScope($templateId);
        if ($template === null) {
            throw new NotFoundHttpException(__('template.not_found'));
        }

        return $this->assembleHtml($template, $previewMode);
    }

    public function renderHtmlForVersion(string $templateId, string $versionId, bool $previewMode = false): string
    {
        $template = $this->templateRepository->findForRenderingWithoutCatalogScope($templateId);
        if ($template === null) {
            throw new NotFoundHttpException(__('template.not_found'));
        }

        // Validate that the version belongs to this template (type + entity id match).
        $entityVersion = $this->entityVersionRepository->findPublishedByIdAndType($versionId, Template::class);
        if ($entityVersion === null || (string) $entityVersion->versionable_id !== $templateId) {
            throw new NotFoundHttpException(__('template.version_not_found'));
        }

        $published = $entityVersion->snapshot_data['template'] ?? [];

        return $this->assembleHtml(new TemplateRenderDto(
            id: $templateId,
            name: $published['name'] ?? $template->name,
            description: $published['description'] ?? null,
            // Las versiones más antiguas no guardaron el tema: se usa el actual.
            themeId: array_key_exists('theme_id', $published) ? $published['theme_id'] : $template->themeId,
            blocks: collect($this->blockLayerResolver->resolveBlocksSnapshot($versionId))
                ->sortBy(static fn (array $block): int => (int) ($block['sort_order'] ?? 0))
                ->values()
                ->all(),
        ), $previewMode);
    }

    private function assembleHtml(TemplateRenderDto $template, bool $previewMode): string
    {
        $theme = $this->resolveTheme($template->themeId);
        $defaultThemeId = $template->themeId !== null ? (string) $template->themeId : '';

        // Temas distintos del por-defecto referenciados por bloques (override por bloque).
        $scopedThemes = $this->resolveScopedBlockThemes(
            array_map(fn ($block) => [
                'theme_id' => isset($block['theme_id']) && $block['theme_id'] !== null ? (string) $block['theme_id'] : null,
                'apply_theme' => (bool) ($block['apply_theme'] ?? true),
            ], $template->blocks),
            $defaultThemeId,
        );

        // El cuerpo del "preview document" se construye a partir de los
        // `default_content` de cada bloque, en orden. Cada bloque empieza
        // con su título como h2 para que el árbol PDF/UA quede correcto
        // si en algún momento alguien decide imprimir el preview.
        $blockHtmlParts = [];
        foreach ($template->blocks as $block) {
            $type = (string) ($block['block_type'] ?? 'content');
            $pageBreakAfter = (bool) ($block['page_break_after'] ?? false);
            $applyTheme = (bool) ($block['apply_theme'] ?? true);
            $themeId = $this->effectiveThemeId(
                isset($block['theme_id']) && $block['theme_id'] !== null ? (string) $block['theme_id'] : null,
                $applyTheme,
                $defaultThemeId,
            );

            $inner = '';
            if ($type === 'cover') {
                // Portada en preview de plantilla: geometría del default_content,
                // sin valores (los placeholders muestran su defaultText).
                $geometry = is_array($block['default_content'] ?? null) ? $block['default_content'] : [];
                $inner = $this->coverRenderer->renderInner($geometry, [], $previewMode, $theme['accessibility']['language'] ?? 'es');
            } elseif ($type === 'index') {
                // Bloque índice: sólo el título; el TOC lo inyecta TocBuilderService.
                $title = (string) ($block['title'] ?? '');
                if ($title !== '') {
                    $inner .= '<h2>'.e($title).'</h2>';
                }
            } elseif ($type !== 'blank') {
                // El título del bloque NO se imprime (metadato): el contenido ya
                // trae sus propios encabezados; imprimirlo duplicaba cada cabecera.
                $default = $block['default_content'] ?? null;
                if (is_array($default) && count($default) > 0) {
                    $inner .= $this->renderTiptapContent($default);
                } elseif (is_string($default) && $default !== '') {
                    // Backwards-compat: algún seed legacy guardaba string en lugar de array.
                    $inner .= '<p>'.e($default).'</p>';
                } else {
                    $inner .= '<p><em>—</em></p>';
                }
            }

            $classes = $this->blockSectionClasses($type, $pageBreakAfter, $applyTheme);
            $anchorId = (string) ($block['id'] ?? '');

            $blockHtmlParts[] = $this->wrapBlockSection(
                $classes,
                $anchorId,
                $anchorId,
                $type,
                $themeId,
                $pageBreakAfter,
                $inner,
            );
        }
        $body = $this->tocBuilder->build(implode("\n", $blockHtmlParts), $this->blocksMeta($template->blocks));

        return View::make('documents.render', [
            'document' => [
                'id' => (string) $template->id,
                'title' => (string) ($template->name ?? 'Plantilla'),
                'subject' => $template->description,
                'lang' => $theme['accessibility']['language'] ?? 'es',
                'body_html' => $body,
            ],
            'theme' => $theme,
            'scoped_themes' => $scopedThemes,
            'preview_mode' => $previewMode,
        ])->render();
    }

    /**
     * Metadata ordenada de bloques para el índice (TocBuilderService).
     *
     * @param  list<array<string, mixed>>  $blocks
     * @return list<array{id: string, title: string, block_type: string, index_config: array<string,mixed>|null}>
     */
    private function blocksMeta(array $blocks): array
    {
        $meta = [];
        foreach ($blocks as $block) {
            $type = (string) ($block['block_type'] ?? 'content');
            $meta[] = [
                'id' => (string) ($block['id'] ?? ''),
                'title' => (string) ($block['title'] ?? ''),
                'block_type' => $type,
                'index_config' => ($type === 'index' && is_array($block['default_content'] ?? null)) ? $block['default_content'] : null,
            ];
        }

        return $meta;
    }
}
