<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\DTOs\Themes\CreateThemeDto;
use App\DTOs\Themes\ThemeDto;
use App\DTOs\Themes\ThemeResolvedDto;
use App\DTOs\Themes\UpdateThemeDto;
use App\Models\Theme;
use App\Services\ThemeStateTransitions;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

interface ThemeRepositoryInterface
{
    /**
     * Listado paginado de themes accesibles al usuario actual.
     * Filtros opcionales: status, search (sobre name/description).
     *
     * @param  array{status?: string, search?: string, team_id?: string}  $filters
     * @return LengthAwarePaginator<int, ThemeDto>
     */
    public function paginate(array $filters, int $perPage = 15): LengthAwarePaginator;

    public function findById(string $id): ?ThemeDto;

    /**
     * Localiza el modelo Theme por su ID o lanza ModelNotFoundException (→ 404).
     * Para uso exclusivo de FormRequests que necesitan el modelo para la policy.
     */
    public function findModelOrFail(string $id): Theme;

    public function create(CreateThemeDto $dto, string $createdBy): ThemeDto;

    public function update(string $id, UpdateThemeDto $dto): ThemeDto;

    /**
     * Cambia únicamente el estado del theme. La validez de la transición la
     * gobierna {@see ThemeStateTransitions}, no este método.
     */
    public function updateStatus(string $id, string $status): ThemeDto;

    public function delete(string $id): void;

    /**
     * Lo usa alguna plantilla o bloque, o alguna versión ya publicada de una plantilla.
     */
    public function isInUse(string $id): bool;

    /**
     * Persiste un theme nuevo derivado del padre `$parentId` aplicando merges
     * profundos en cada bucket JSONB sobre los valores del padre.
     *
     * @param  array<string, mixed>|null  $paletteOverrides
     * @param  array<string, mixed>|null  $typographyOverrides
     * @param  array<string, mixed>|null  $layoutOverrides
     * @param  array<string, mixed>|null  $accessibilityOverrides
     */
    public function clone(
        string $parentId,
        string $createdBy,
        ?string $name,
        ?array $paletteOverrides,
        ?array $typographyOverrides,
        ?array $layoutOverrides,
        ?array $accessibilityOverrides,
    ): ThemeDto;

    /**
     * Fetch resolved theme data for rendering by theme ID.
     * Returns theme assets and styling configuration as DTO.
     * Returns null if theme not found.
     */
    public function findThemeResolvedById(string $id): ?ThemeResolvedDto;

    /**
     * Carga palette/typography de varios themes por id (para CSS scopeado por
     * bloque en el render). Los ids no encontrados se omiten.
     *
     * @param  list<string>  $ids
     * @return array<int, array{id: string, palette: array<string,mixed>, typography: array<string,mixed>}>
     */
    public function findScopedThemesByIds(array $ids): array;
}
