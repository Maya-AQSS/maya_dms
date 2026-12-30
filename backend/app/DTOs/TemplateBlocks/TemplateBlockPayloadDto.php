<?php

declare(strict_types=1);

namespace App\DTOs\TemplateBlocks;

/**
 * Block payload extracted from TemplateBlock model.
 * Passed to Services to avoid model coupling.
 */
readonly class TemplateBlockPayloadDto
{
    public function __construct(
        public string $blockId,
        public string $title,
        /** TipTap JSON ({@see TemplateBlock::$casts}) or legacy plain text. */
        public mixed $description,
        public mixed $defaultContent,
        public mixed $blockState,
        public int $sortOrder,
        public mixed $blockType = 'content',
        public bool $pageBreakAfter = false,
        public ?string $themeId = null,
        public bool $applyTheme = true,
    ) {}

    /**
     * Fuente ÚNICA de la forma de un bloque en snapshots de plantilla. Todos los
     * builders de snapshot (publicación, envío a revisión, clonado) deben pasar
     * por aquí para no volver a omitir `block_type`/maquetación.
     */
    public static function fromModel(\App\Models\TemplateBlock $b): self
    {
        return new self(
            blockId: (string) $b->id,
            title: (string) ($b->title ?? ''),
            description: $b->description,
            defaultContent: $b->default_content,
            blockState: $b->block_state,
            sortOrder: (int) $b->sort_order,
            blockType: $b->block_type ?? 'content',
            pageBreakAfter: (bool) $b->page_break_after,
            themeId: $b->theme_id !== null ? (string) $b->theme_id : null,
            applyTheme: (bool) ($b->apply_theme ?? true),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $state = $this->blockState instanceof \BackedEnum ? $this->blockState->value : $this->blockState;
        $type = $this->blockType instanceof \BackedEnum ? $this->blockType->value : ($this->blockType ?? 'content');

        return [
            'id' => $this->blockId,
            'block_type' => $type,
            'title' => $this->title,
            'description' => $this->description,
            'default_content' => $this->defaultContent,
            'block_state' => $state,
            'page_break_after' => $this->pageBreakAfter,
            'theme_id' => $this->themeId,
            'apply_theme' => $this->applyTheme,
            'sort_order' => $this->sortOrder,
        ];
    }

    /**
     * Inversa de {@see self::toArray}: columnas de `template_blocks` a partir de un bloque
     * guardado en un snapshot (los más antiguos no llevan todos los campos).
     *
     * @param  array<string, mixed>  $block
     * @return array<string, mixed>
     */
    public static function columnsFromSnapshot(array $block, int $index = 0): array
    {
        $string = static fn (string $key, ?string $default): ?string => is_string($block[$key] ?? null) ? $block[$key] : $default;

        return [
            'title' => is_scalar($block['title'] ?? null) ? (string) $block['title'] : null,
            'description' => $block['description'] ?? null,
            'default_content' => $block['default_content'] ?? null,
            'block_state' => $string('block_state', 'editable'),
            'sort_order' => (int) ($block['sort_order'] ?? $index),
            'block_type' => $string('block_type', 'content'),
            'page_break_after' => (bool) ($block['page_break_after'] ?? false),
            'theme_id' => $string('theme_id', null),
            'apply_theme' => (bool) ($block['apply_theme'] ?? true),
        ];
    }
}
