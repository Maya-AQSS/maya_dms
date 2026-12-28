<?php

declare(strict_types=1);

namespace App\Http\Requests\Concerns;

use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Tema que se puede poner a una plantilla o a un bloque: publicado y sin borrar, que son los que
 * ofrece el selector. El que ya tenía se admite aunque después se haya archivado.
 */
trait ValidatesAssignableTheme
{
    private function assignableTheme(?string $currentThemeId = null): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail) use ($currentThemeId): void {
            $isAssignable = $value === $currentThemeId || DB::table('themes')
                ->where('id', $value)->where('status', 'published')->whereNull('deleted_at')->exists();
            if (! $isAssignable) {
                $fail('validation.exists')->translate();
            }
        };
    }
}
