<?php

declare(strict_types=1);

namespace App\DTOs\Documents;

/**
 * Lo que se pinta o se exporta de un documento: su copia de trabajo o una versión publicada.
 */
final readonly class DocumentCopyDto
{
    /**
     * @param  string|null  $description  La de la plantilla.
     * @param  string|null  $themeId  Tema por defecto, el de la plantilla.
     * @param  list<BlockDisplayDto>  $blocks  Los que tiene el documento, en orden.
     */
    public function __construct(
        public string $title,
        public ?string $description,
        public ?string $themeId,
        public array $blocks,
    ) {}
}
