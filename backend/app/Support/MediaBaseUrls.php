<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Direcciones desde las que un documento puede mostrar imágenes por URL: solo la ruta
 * `media` de esta API, con el nombre actual y los anteriores (config/media.php).
 */
final class MediaBaseUrls
{
    /** @return list<string> */
    public static function all(): array
    {
        $bases = [];
        foreach ([url('/'), ...(array) config('media.previous_app_urls')] as $root) {
            // El esquema guardado depende de lo que el proxy anunciara al subir la imagen.
            $host = preg_replace('#^https?://#i', '', rtrim((string) $root, '/'));
            $bases[] = "https://{$host}/api/v1/media";
            $bases[] = "http://{$host}/api/v1/media";
        }

        return array_values(array_unique($bases));
    }
}
