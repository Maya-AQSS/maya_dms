<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\MediaType;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Resuelve un path interno de media (`covers/{uuid}/{uuid}` o
 * `themes/{uuid}/{uuid}`) a una URL embebible en el HTML de render:
 *   - preview (iframe blob): `data:` URI base64 (el iframe no puede leer file://).
 *   - PDF: `file://`, que {@see MediaInliner} incrusta justo antes de WeasyPrint.
 *     No se incrusta aquí para que el HTML siga cabiendo en el tope del índice
 *     ({@see TocBuilderService}).
 *
 * Fuente única de verdad para CoverRenderService y el Blade `documents.render`
 * (antes duplicada en ambos). Valida anti path-traversal: sólo acepta los dos
 * prefijos conocidos con nombre de archivo UUID; rechaza `..` y rutas arbitrarias
 * aunque el path provenga de datos manipulados.
 */
final class MediaAssetResolver
{
    private const SAFE_PATH = '#^(covers|themes)/[0-9a-f-]{36}/[0-9a-f-]{36}$#i';

    public static function resolve(?string $relativePath, bool $previewMode): ?string
    {
        if (! $relativePath) {
            return null;
        }
        $relativePath = ltrim($relativePath, '/');
        if (preg_match(self::SAFE_PATH, $relativePath) !== 1) {
            return null;
        }
        $absolute = Storage::disk('media')->path($relativePath);
        if (! is_file($absolute)) {
            Log::warning('render.media_missing', ['path' => $relativePath]);

            return null;
        }

        return $previewMode ? self::dataUri($relativePath) : 'file://'.$absolute;
    }

    /**
     * Imagen del disco `media` como `data:` URI, o null (y un aviso en el log) si
     * no se puede leer o su contenido no es una imagen.
     */
    public static function dataUri(string $relativePath): ?string
    {
        $contents = @file_get_contents(Storage::disk('media')->path($relativePath));
        if ($contents === false) {
            Log::warning('render.media_missing', ['path' => $relativePath]);

            return null;
        }

        $mime = MediaType::detect($contents);
        if (! MediaType::isImage($mime)) {
            Log::warning('render.media_not_image', ['path' => $relativePath, 'mime' => $mime]);

            return null;
        }

        return 'data:'.$mime.';base64,'.base64_encode($contents);
    }

    /** Path relativo de un `file://` emitido por {@see resolve()}, o null si es otro fichero. */
    public static function pathFromFileUrl(string $url): ?string
    {
        $root = 'file://'.Storage::disk('media')->path('');
        if (! str_starts_with($url, $root)) {
            return null;
        }
        $relativePath = ltrim(substr($url, strlen($root)), '/');

        return preg_match(self::SAFE_PATH, $relativePath) === 1 ? $relativePath : null;
    }
}
