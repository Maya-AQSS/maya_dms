<?php

declare(strict_types=1);

namespace App\Http\Requests\Themes\Concerns;

/**
 * Validación del interior del layout, común a crear, editar y clonar, y saneado
 * de sus campos derivados (solo lectura) antes de persistir.
 */
trait SanitizesThemeLayout
{
    /**
     * El tamaño de página y las regiones acaban en el CSS y el HTML del PDF.
     *
     * @return array<string, list<string>>
     */
    protected function layoutContentRules(): array
    {
        return [
            'layout.page.size' => ['nullable', 'string', 'in:A4,Letter,A3'],
            'layout.page.margin_cm' => ['nullable', 'array'],

            'layout.regions.*' => ['array'],
            'layout.regions.*.props' => ['nullable', 'array'],
            'layout.regions.*.props.src' => ['nullable', 'string', 'regex:/^themes\/[a-f0-9\-]{36}\/[a-f0-9\-]{36}$/'],
            'layout.regions.*.props.text' => ['nullable', 'string'],
            'layout.regions.*.props.alt' => ['nullable', 'string', 'max:500'],
            'layout.regions.*.props.opacity' => ['nullable', 'numeric', 'between:0,1'],
            'layout.regions.*.props.rotate' => ['nullable', 'numeric', 'between:-360,360'],
            'layout.regions.*.props.objectFit' => ['nullable', 'string', 'in:cover,contain,stretch'],

            // Geometría absoluta en mm (relativa a la esquina superior-izq).
            'layout.regions.*.box' => ['nullable', 'array'],
            'layout.regions.*.box.x' => ['nullable', 'numeric', 'between:0,2000'],
            'layout.regions.*.box.y' => ['nullable', 'numeric', 'between:0,2000'],
            'layout.regions.*.box.w' => ['nullable', 'numeric', 'between:0,2000'],
            'layout.regions.*.box.h' => ['nullable', 'numeric', 'between:0,2000'],
            'layout.regions.*.box.z' => ['nullable', 'integer', 'between:0,9999'],
        ];
    }

    /**
     * Devuelve copia del layout sin los campos derivados (srcUrl, etc).
     * No muta el input.
     *
     * @param  array<string, mixed>  $layout
     * @return array<string, mixed>
     */
    protected function stripDerivedLayoutFields(array $layout): array
    {
        if (empty($layout['regions']) || ! is_array($layout['regions'])) {
            return $layout;
        }

        // Copia inmutable: map + array_replace
        $cleanRegions = array_map(function (array $region) {
            if (empty($region['props']) || ! is_array($region['props'])) {
                return $region;
            }

            // Copia del props sin srcUrl
            $cleanProps = array_filter(
                $region['props'],
                fn ($key) => $key !== 'srcUrl',
                ARRAY_FILTER_USE_KEY
            );

            return array_replace($region, ['props' => $cleanProps]);
        }, $layout['regions']);

        return array_replace($layout, ['regions' => $cleanRegions]);
    }
}
