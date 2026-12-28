<?php

declare(strict_types=1);

use App\Services\ThemeImageService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

function svgWithEntities(string $dtd, string $body, string $attrs = ''): string
{
    return '<?xml version="1.0"?><!DOCTYPE svg ['.$dtd.']><svg xmlns="http://www.w3.org/2000/svg" '.$attrs.'>'.$body.'</svg>';
}

function uploadSvg(string $svg): string
{
    Storage::fake('media');
    $dto = app(ThemeImageService::class)->upload('t', UploadedFile::fake()->createWithContent('logo.svg', $svg));

    return (string) Storage::disk('media')->get($dto->src);
}

it('expands the namespace value of a single-quoted entity', function () {
    expect(uploadSvg(svgWithEntities("<!ENTITY ns_x 'http://ns.example/a/'>", '<desc>&ns_x;</desc><rect width="1" height="1"/>')))
        ->toContain('<rect')->not->toContain('&ns_x;');
});

it('accepts the namespace block written by Illustrator', function () {
    $dtd = implode('', array_map(
        fn (string $name) => "<!ENTITY {$name} \"http://ns.adobe.com/{$name}/1.0/\">",
        ['ns_extend', 'ns_ai', 'ns_graphs', 'ns_vars', 'ns_imrep', 'ns_sfw', 'ns_custom', 'ns_adobe_xpath', 'ns_svg', 'ns_xlink'],
    ));
    $attrs = 'xmlns:x="&ns_extend;" xmlns:i="&ns_ai;" xmlns:graph="&ns_graphs;"';

    expect(uploadSvg(svgWithEntities($dtd, '<rect width="1" height="1"/>', $attrs)))->toContain('<rect');
});

it('rejects entities outside the ns_ http(s) form', function (string $dtd, string $ref) {
    expect(fn () => uploadSvg(svgWithEntities($dtd, "<desc>{$ref}</desc><rect width=\"1\" height=\"1\"/>")))
        ->toThrow(ValidationException::class);
})->with([
    'otro nombre con URL http' => ['<!ENTITY otra "http://ns.example/">', '&otra;'],
    'ns_ con esquema no http' => ['<!ENTITY ns_js "javascript:alert(1)">', '&ns_js;'],
    'ns_ con marcado' => ['<!ENTITY ns_m "http://x/<b>y</b>">', '&ns_m;'],
    'ns_ que apunta a otra entidad' => ['<!ENTITY ns_a "http://x/"><!ENTITY ns_b "http://x/&ns_a;">', '&ns_b;'],
]);

it('rejects an expansion above the 10 MB limit before building it', function () {
    $svg = svgWithEntities('<!ENTITY ns_x "http://x/'.str_repeat('a', 40_000).'">', '<desc>'.str_repeat('&ns_x;', 400).'</desc>');
    expect(strlen($svg))->toBeLessThan(50_000);

    $before = memory_get_peak_usage();
    expect(fn () => uploadSvg($svg))->toThrow(ValidationException::class, __('validation.theme_image.too_large'));
    expect(memory_get_peak_usage() - $before)->toBeLessThan(10 * 1024 * 1024);
});

it('rejects a DOCTYPE with too many entities', function () {
    $dtd = implode('', array_map(fn (int $i) => "<!ENTITY ns_{$i} \"http://x/{$i}\">", range(1, 51)));

    expect(fn () => uploadSvg(svgWithEntities($dtd, '<rect width="1" height="1"/>')))->toThrow(ValidationException::class);
});
