<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Tipo de un fichero de media según su contenido. El que declaran quien lo sube
 * o el servidor remoto no cuenta.
 */
final class MediaType
{
    public const SVG = 'image/svg+xml';

    /** Mapas de bits que el navegador puede abrir en línea sin ejecutar nada. */
    public const RASTER = ['image/png', 'image/jpeg', 'image/webp', 'image/gif'];

    public static function detect(string $content): string
    {
        return (new \finfo(FILEINFO_MIME_TYPE))->buffer($content) ?: 'application/octet-stream';
    }

    public static function isImage(string $mimeType): bool
    {
        return $mimeType === self::SVG || in_array($mimeType, self::RASTER, true);
    }
}
