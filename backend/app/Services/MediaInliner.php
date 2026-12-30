<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\MediaType;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Incrusta como `data:` las imágenes propias de un HTML ya renderizado: las de
 * tema y portada (`file://` de {@see MediaAssetResolver}) y las de los bloques
 * (URL firmada de {@see MediaService}). Así el conversor a PDF o a Word no
 * necesita leer ficheros ni salir a la red.
 */
class MediaInliner
{
    /** En dos pasos: con uno solo, un atributo de millones de caracteres agota el límite de PCRE. */
    private const IMG = '/<img\b[^>]*+>/i';

    private const SRC = '/\ssrc="([^"]*+)"/i';

    private const SIGNED_MEDIA_PATH = '#/api/v1/media/([0-9a-f-]{36})$#i';

    /** La misma imagen se incrusta entera cada vez que aparece. */
    private const MAX_TOTAL_BYTES = 100 * 1024 * 1024;

    public function __construct(
        private readonly MediaService $mediaService,
    ) {}

    /**
     * Copia el HTML con sus imágenes a un stream temporal, de una en una para que
     * un documento con muchas fotos no las tenga todas en memoria.
     *
     * @return resource
     */
    public function toStream(string $html)
    {
        $stream = fopen('php://temp', 'r+b');
        if ($stream === false) {
            throw new \RuntimeException('No se pudo abrir el fichero temporal del HTML de exportación.');
        }

        $offset = 0;
        $inlinedBytes = 0;
        while (preg_match(self::IMG, $html, $img, PREG_OFFSET_CAPTURE, $offset) === 1) {
            [$tag, $tagOffset] = $img[0];
            if (preg_match(self::SRC, $tag, $match, PREG_OFFSET_CAPTURE) !== 1) {
                fwrite($stream, substr($html, $offset, $tagOffset + strlen($tag) - $offset));
                $offset = $tagOffset + strlen($tag);

                continue;
            }
            [$src, $srcOffset] = $match[1];
            $srcOffset += $tagOffset;
            fwrite($stream, substr($html, $offset, $srcOffset - $offset));

            $dataUri = $this->dataUri($src);
            if ($dataUri !== null && $inlinedBytes + strlen($dataUri) > self::MAX_TOTAL_BYTES) {
                Log::warning('render.media_over_limit', ['limit_bytes' => self::MAX_TOTAL_BYTES]);
                $dataUri = null;
            }
            $inlinedBytes += strlen($dataUri ?? '');

            fwrite($stream, $dataUri ?? $src);
            $offset = $srcOffset + strlen($src);
        }
        if (preg_last_error() !== PREG_NO_ERROR) {
            Log::error('render.media_scan_failed', ['reason' => preg_last_error_msg()]);
        }
        fwrite($stream, substr($html, $offset));
        rewind($stream);

        return $stream;
    }

    /**
     * `data:` URI de una imagen propia, o null si el `src` (tal como está en el
     * HTML) no es nuestro o no se puede leer.
     */
    public function dataUri(string $src): ?string
    {
        $url = html_entity_decode($src, ENT_QUOTES | ENT_HTML5);

        $path = MediaAssetResolver::pathFromFileUrl($url);
        if ($path !== null) {
            return MediaAssetResolver::dataUri($path);
        }

        if (preg_match(self::SIGNED_MEDIA_PATH, (string) parse_url($url, PHP_URL_PATH), $match) !== 1) {
            return null;
        }
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $param = static fn (string $key): ?string => is_string($query[$key] ?? null) ? $query[$key] : null;

        try {
            $contents = $this->mediaService->retrieve($match[1], $param('ct'), $param('ci'), $param('token'));
        } catch (HttpException $e) {
            Log::warning('render.media_missing', ['media' => $match[1], 'reason' => $e->getMessage()]);

            return null;
        }

        $mime = MediaType::detect($contents);
        if (! in_array($mime, MediaType::RASTER, true)) {
            Log::warning('render.media_unsupported', ['media' => $match[1], 'type' => $mime]);

            return null;
        }

        return 'data:'.$mime.';base64,'.base64_encode($contents);
    }
}
