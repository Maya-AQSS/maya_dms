<?php

declare(strict_types=1);

namespace App\Http\Requests\Themes;

use App\DTOs\Themes\UpdateThemeDto;
use App\Http\Requests\Themes\Concerns\SanitizesThemeLayout;
use App\Repositories\Contracts\ThemeRepositoryInterface;
use Illuminate\Foundation\Http\FormRequest;

class UpdateThemeRequest extends FormRequest
{
    use SanitizesThemeLayout;

    public function authorize(): bool
    {
        $theme = app(ThemeRepositoryInterface::class)->findModelOrFail($this->route('theme'));

        return $this->user()->can('update', $theme);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            // El estado no se edita vía PATCH: las transiciones pasan por los
            // endpoints dedicados POST /themes/{id}/publish y /archive.
            'status' => ['prohibited'],

            'palette' => ['sometimes', 'array'],
            'palette.primary' => ['sometimes', 'string', 'regex:/^#[0-9a-fA-F]{3,8}$/'],
            'palette.secondary' => ['sometimes', 'string', 'regex:/^#[0-9a-fA-F]{3,8}$/'],
            'palette.text' => ['sometimes', 'string', 'regex:/^#[0-9a-fA-F]{3,8}$/'],
            'palette.background' => ['sometimes', 'string', 'regex:/^#[0-9a-fA-F]{3,8}$/'],
            'palette.accent' => ['sometimes', 'string', 'regex:/^#[0-9a-fA-F]{3,8}$/'],

            'typography' => ['sometimes', 'array'],
            'typography.heading_font' => ['sometimes', 'string', 'max:255'],
            'typography.body_font' => ['sometimes', 'string', 'max:255'],
            'typography.base_size_pt' => ['sometimes', 'integer', 'min:6', 'max:24'],
            'typography.line_height' => ['sometimes', 'numeric', 'min:1.0', 'max:3.0'],

            'layout' => ['sometimes', 'array'],
            'layout.regions' => ['sometimes', 'array'],
            'layout.page' => ['sometimes', 'array'],
            ...$this->layoutContentRules(),

            'accessibility' => ['sometimes', 'array'],
            'accessibility.language' => ['sometimes', 'string', 'size:2'],
            'accessibility.title' => ['sometimes', 'nullable', 'string', 'max:255'],
            'accessibility.subject' => ['sometimes', 'nullable', 'string', 'max:500'],
            'accessibility.author' => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }

    public function toUpdateDto(): UpdateThemeDto
    {
        $v = $this->validated();

        // Layout desde el input crudo (no validated()): preserva type/id/grid
        // de cada region; la validación de seguridad ya corrió sobre el input.
        $layout = $this->has('layout') ? $this->stripDerivedLayoutFields((array) $this->input('layout')) : null;

        return new UpdateThemeDto(
            name: $v['name'] ?? null,
            description: $v['description'] ?? null,
            status: null, // las transiciones de estado no pasan por PATCH (ver rules()).
            palette: $v['palette'] ?? null,
            typography: $v['typography'] ?? null,
            layout: $layout,
            accessibility: $v['accessibility'] ?? null,
            setDescription: array_key_exists('description', $v),
        );
    }
}
