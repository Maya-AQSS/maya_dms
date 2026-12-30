<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Document;
use App\Models\JwtUser;
use Illuminate\Support\Collection;

/**
 * Comprueba si el contexto académico del documento (snapshot cabezal) solapa
 * con el perfil del usuario (tipos/estudios/módulos, unión OR).
 *
 * Usado para acotar clonar y abrir nueva versión sin alterar la visibilidad de
 * catálogo ni el resto de mutaciones que siguen en {@see DocumentPolicy::viewScoped()}.
 */
final class DocumentAcademicContextMatcher
{
    public static function matches(JwtUser $user, Document $document): bool
    {
        return isset(self::matchingIds($user, collect([$document]))[(string) $document->getKey()]);
    }

    /**
     * Los documentos del lote que coinciden, por id.
     *
     * @param  Collection<int, Document>  $documents
     * @return array<string, true>
     */
    public static function matchingIds(JwtUser $user, Collection $documents): array
    {
        [$matching, $pending] = $documents
            ->partition(static fn (Document $document): bool => self::matchesProfileLists($user, $document))
            ->map(static fn (Collection $part): array => $part->map(static fn (Document $d): string => (string) $d->getKey())->all());

        $pending = array_values(array_filter($pending));
        if ($pending !== []) {
            array_push($matching, ...Document::query()
                ->withoutGlobalScope('user_access')
                ->whereKey($pending)
                ->where(function ($query) use ($user) {
                    Document::applyAcademicOverlapForTableAlias(
                        $query,
                        (string) $user->getAuthIdentifier(),
                        'documents',
                    );
                })
                ->pluck('documents.id'));
        }

        return array_fill_keys($matching, true);
    }

    private static function matchesProfileLists(JwtUser $user, Document $document): bool
    {
        $studyTypeId = self::normalizeId($document->study_type_id);
        $studyId = self::normalizeId($document->study_id);
        $moduleId = self::normalizeId($document->module_id);

        if ($studyTypeId !== null && in_array($studyTypeId, $user->studyTypeIds, true)) {
            return true;
        }

        if ($studyId !== null && in_array($studyId, $user->studyIds, true)) {
            return true;
        }

        if ($moduleId !== null && in_array($moduleId, $user->moduleIds, true)) {
            return true;
        }

        return false;
    }

    private static function normalizeId(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }
}
