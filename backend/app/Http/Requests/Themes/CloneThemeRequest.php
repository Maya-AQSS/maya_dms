<?php

declare(strict_types=1);

namespace App\Http\Requests\Themes;

use App\DTOs\Themes\CloneThemeDto;
use App\Http\Requests\Themes\Concerns\SanitizesThemeLayout;
use App\Repositories\Contracts\ThemeRepositoryInterface;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Arr;

class CloneThemeRequest extends FormRequest
{
    use SanitizesThemeLayout;

    public function authorize(): bool
    {
        $theme = app(ThemeRepositoryInterface::class)->findModelOrFail($this->route('theme'));

        return $this->user()->can('clone', $theme);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        // Lo que se cambia al clonar cumple las mismas reglas que al crear.
        return [
            ...Arr::except((new StoreThemeRequest)->rules(), ['description', 'team_id']),
            'name' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function toCloneDto(): CloneThemeDto
    {
        $v = $this->validated();

        // Layout desde el input crudo, como al crear: validated() descarta las
        // claves sin regla de cada región (type, id, grid).
        $layout = $this->input('layout') !== null
            ? $this->stripDerivedLayoutFields((array) $this->input('layout'))
            : null;

        return new CloneThemeDto(
            name: $v['name'] ?? null,
            paletteOverrides: $v['palette'] ?? null,
            typographyOverrides: $v['typography'] ?? null,
            layoutOverrides: $layout,
            accessibilityOverrides: $v['accessibility'] ?? null,
        );
    }
}
