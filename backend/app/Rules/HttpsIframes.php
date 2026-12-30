<?php

declare(strict_types=1);

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Los marcos del contenido de un bloque solo pueden cargar páginas `https:`.
 *
 * El editor ya no los inserta: quedan los del contenido antiguo. Al llevarlo a otra versión de la
 * plantilla se admite también `http:`, para no impedir que se conserve.
 */
final readonly class HttpsIframes implements ValidationRule
{
    public function __construct(private bool $isExistingContent = false) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_array($value) && ! $this->accepts($value)) {
            $fail(__('validation.block_content.iframe'));
        }
    }

    /** @param array<mixed> $node */
    private function accepts(array $node): bool
    {
        if (($node['type'] ?? null) === 'iframe') {
            $src = is_array($node['attrs'] ?? null) ? $node['attrs']['src'] ?? '' : '';
            $scheme = $this->isExistingContent ? 'https?' : 'https';
            if ($src !== '' && (! is_string($src) || preg_match("#^{$scheme}://#i", $src) !== 1)) {
                return false;
            }
        }

        return array_all($node, fn (mixed $child): bool => ! is_array($child) || $this->accepts($child));
    }
}
