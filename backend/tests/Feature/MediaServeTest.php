<?php

declare(strict_types=1);

use App\Support\ThemeMediaUrl;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    Storage::fake('media');
});

function serveMedia(string $content): TestResponse
{
    $path = 'themes/'.Str::uuid().'/'.Str::uuid();
    Storage::disk('media')->put($path, $content);

    return test()->get((string) ThemeMediaUrl::build($path))->assertOk();
}

it('opens raster images inline with their own type', function () {
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');

    serveMedia($png)
        ->assertHeader('Content-Type', 'image/png')
        ->assertHeaderMissing('Content-Disposition');
});

it('serves anything else as an inert download', function (string $content, string $extension) {
    $response = serveMedia($content)
        ->assertHeader('Content-Type', 'application/octet-stream')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Content-Security-Policy', "default-src 'none'; sandbox");

    expect($response->headers->get('Content-Disposition'))->toMatch('/^attachment; filename="[a-f0-9-]{36}'.preg_quote($extension).'"$/');
})->with([
    'SVG' => ['<svg xmlns="http://www.w3.org/2000/svg"><rect width="1" height="1"/></svg>', '.svg'],
    'HTML guardado antes de comprobar el contenido' => ['<!DOCTYPE html><html><body><script>alert(1)</script></body></html>', ''],
    'SVG con comentario inicial largo' => ['<!--'.str_repeat('x', 600).'--><svg xmlns="http://www.w3.org/2000/svg"></svg>', ''],
]);
