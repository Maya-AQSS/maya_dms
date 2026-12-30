<?php

declare(strict_types=1);

namespace App\Http\Requests\Concerns;

use Closure;
use Illuminate\Support\Str;

trait ParsesFavoriteIds
{
    /**
     * @return list<mixed>
     */
    private function favoriteIdsRules(): array
    {
        return ['nullable', 'string', 'max:4000', function (string $attribute, mixed $value, Closure $fail): void {
            if (! array_all($this->parseFavoriteIds() ?? [], static fn (string $id): bool => Str::isUuid($id))) {
                $fail('validation.uuid')->translate();
            }
        }];
    }

    /**
     * Parsea `favorite_ids` (CSV de ids) a una lista, o null si vacío.
     *
     * @return list<string>|null
     */
    private function parseFavoriteIds(): ?array
    {
        $raw = $this->input('favorite_ids');
        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }
        $ids = array_values(array_filter(array_map('trim', explode(',', $raw)), fn ($v) => $v !== ''));

        return $ids === [] ? null : $ids;
    }
}
