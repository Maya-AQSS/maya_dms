<?php

declare(strict_types=1);

use App\Services\ThemeImageService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use League\Flysystem\UnableToWriteFile;

// 203.0.114.10 es una IP pública literal: evita resolver DNS. Http::fake impide que salga la petición.
const REMOTE_IMAGE = 'http://203.0.114.10/logo';

const PNG_1X1 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

beforeEach(function () {
    Storage::fake('media');
    Http::preventStrayRequests();
});

it('pins the validated IP on the port of the URL and does not follow redirects', function (string $url, string $pin) {
    $options = null;
    Http::fake(function (Request $request, array $sent) use (&$options) {
        $options = $sent;

        return Http::response(base64_decode(PNG_1X1), 200, ['Content-Type' => 'image/png']);
    });

    app(ThemeImageService::class)->ingestFromUrl('t', $url);

    expect($options['allow_redirects'])->toBeFalse()
        ->and($options['curl'][CURLOPT_RESOLVE])->toBe([$pin]);
})->with([
    'http' => ['http://203.0.114.10/logo', '203.0.114.10:80:203.0.114.10'],
    'https' => ['https://203.0.114.10/logo', '203.0.114.10:443:203.0.114.10'],
    'otro puerto' => ['http://203.0.114.10:8080/logo', '203.0.114.10:8080:203.0.114.10'],
    'IPv6 pública' => ['http://[2a00:1450:4003:80e::2003]/logo', '[2a00:1450:4003:80e::2003]:80:2a00:1450:4003:80e::2003'],
]);

it('sanitizes a remote SVG whatever its beginning or encoding', function (string $body) {
    Http::fake([REMOTE_IMAGE => Http::response($body, 200, ['Content-Type' => 'image/svg+xml; charset=utf-8'])]);

    $dto = app(ThemeImageService::class)->ingestFromUrl('t', REMOTE_IMAGE);
    $stored = mb_convert_encoding((string) Storage::disk('media')->get($dto->src), 'UTF-8', 'UTF-8, UTF-16');

    expect(str_replace("\0", '', $stored))->toContain('<rect')->not->toContain('<script');
})->with(function () {
    $svg = '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script><rect width="1" height="1"/></svg>';

    yield 'normal' => [$svg];
    yield 'comentario inicial largo' => ['<!--'.str_repeat('x', 600).'-->'.$svg];
    yield 'UTF-16' => ["\xFF\xFE".mb_convert_encoding($svg, 'UTF-16LE', 'UTF-8')];
});

it('rejects content that is not an image whatever type it declares', function (string $declared) {
    Http::fake([REMOTE_IMAGE => Http::response(
        '<!DOCTYPE html><html><body><script>alert(1)</script></body></html>',
        200,
        ['Content-Type' => $declared],
    )]);

    expect(fn () => app(ThemeImageService::class)->ingestFromUrl('t', REMOTE_IMAGE))
        ->toThrow(ValidationException::class, __('validation.theme_image.not_image'));
    expect(Storage::disk('media')->allFiles())->toBe([]);
})->with(['image/png', 'image/svg+xml']);

it('rejects unusable responses without storing anything', function (int $status, array $headers, string $message, int $padding = 0) {
    Http::fake([REMOTE_IMAGE => Http::response(base64_decode(PNG_1X1).str_repeat('a', $padding), $status, $headers)]);

    expect(fn () => app(ThemeImageService::class)->ingestFromUrl('t', REMOTE_IMAGE))
        ->toThrow(ValidationException::class, __('validation.theme_image.'.$message));
    expect(Storage::disk('media')->allFiles())->toBe([]);
})->with([
    'redirección' => [302, ['Location' => 'http://127.0.0.1/', 'Content-Type' => 'image/png'], 'download_failed'],
    'no es imagen' => [200, ['Content-Type' => 'text/html'], 'not_image'],
    'más de 10 MB' => [200, ['Content-Type' => 'image/png'], 'too_large', 10 * 1024 * 1024],
]);

it('rejects forbidden addresses before any request', function (string $url) {
    Http::fake();

    expect(fn () => app(ThemeImageService::class)->ingestFromUrl('t', $url))->toThrow(ValidationException::class);
    Http::assertNothingSent();
})->with([
    'CGNAT' => 'http://100.64.0.1/a.png',
    'enlace local (metadatos)' => 'http://169.254.169.254/a.png',
    'IPv6 loopback' => 'http://[::1]/a.png',
    'IPv4 dentro de IPv6' => 'http://[::ffff:127.0.0.1]/a.png',
    'IP en decimal' => 'http://2130706433/a.png',
    'usuario en la URL' => 'http://x@203.0.114.10/a.png',
    'otro esquema' => 'ftp://203.0.114.10/a.png',
    'red de protocolos' => 'http://192.0.0.8/a.png',
    'documentación' => 'http://203.0.113.10/a.png',
    'pruebas de rendimiento' => 'http://198.19.255.1/a.png',
    'relés 6to4' => 'http://192.88.99.1/a.png',
    'multicast' => 'http://224.0.0.1/a.png',
    'NAT64 a metadatos' => 'http://[64:ff9b::a9fe:a9fe]/a.png',
    'NAT64 local' => 'http://[64:ff9b:1::a9fe:a9fe]/a.png',
    '6to4' => 'http://[2002:7f00:1::1]/a.png',
    'Teredo' => 'http://[2001:0:7f00:1::1]/a.png',
    'documentación IPv6' => 'http://[2001:db8::1]/a.png',
    'IPv6 de sitio' => 'http://[fec0::1]/a.png',
    'IPv6 única local' => 'http://[fd00::1]/a.png',
    'IPv6 multicast' => 'http://[ff0e::1]/a.png',
]);

it('records why a download failed', function () {
    Log::spy();
    Http::fake([REMOTE_IMAGE => Http::response('', 500, ['Content-Type' => 'image/png'])]);

    expect(fn () => app(ThemeImageService::class)->ingestFromUrl('t', REMOTE_IMAGE))
        ->toThrow(ValidationException::class, __('validation.theme_image.download_failed'));

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context) => $message === 'theme_image.download_failed'
            && $context['exception'] instanceof Throwable)
        ->once();
});

it('reports a disk failure that the user only sees as a validation error', function () {
    Exceptions::fake();
    Http::fake([REMOTE_IMAGE => Http::response(base64_decode(PNG_1X1), 200, ['Content-Type' => 'image/png'])]);
    Storage::shouldReceive('disk->put')->andThrow(UnableToWriteFile::atLocation('themes/x', 'disco lleno'));

    expect(fn () => app(ThemeImageService::class)->ingestFromUrl('t', REMOTE_IMAGE))
        ->toThrow(ValidationException::class, __('validation.theme_image.storage_failed'));

    Exceptions::assertReported(UnableToWriteFile::class);
});
