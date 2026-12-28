<?php

declare(strict_types=1);

use App\Services\MediaAssetResolver;
use App\Services\MediaInliner;
use App\Services\MediaService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

const INLINER_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

beforeEach(function () {
    Storage::fake('media');
    Log::spy();
});

function inlined(string $html): string
{
    return (string) stream_get_contents(app(MediaInliner::class)->toStream($html));
}

function uploadedMediaUrl(?string $type = null): string
{
    $file = UploadedFile::fake()->createWithContent('a.png', (string) base64_decode(INLINER_PNG));

    return app(MediaService::class)->store($file, $type, $type === null ? null : (string) Str::uuid())->url;
}

it('embeds the images uploaded to a block through their signed URL', function (?string $type) {
    $html = '<p>uno</p><img src="'.e(uploadedMediaUrl($type)).'" alt="foto"><p>dos</p>';

    expect(inlined($html))->toBe('<p>uno</p><img src="data:image/png;base64,'.INLINER_PNG.'" alt="foto"><p>dos</p>');
})->with(['document', 'block', null]);

it('embeds cover images', function () {
    $path = 'covers/'.Str::uuid().'/'.Str::uuid();
    Storage::disk('media')->put($path, (string) base64_decode(INLINER_PNG));

    expect(inlined('<img src="'.MediaAssetResolver::resolve($path, false).'" alt="">'))
        ->toBe('<img src="data:image/png;base64,'.INLINER_PNG.'" alt="">');
});

it('leaves alone whatever is not one of our images', function (Closure $src) {
    $html = '<img src="'.e($src()).'" alt="x">';

    expect(inlined($html))->toBe($html);
})->with([
    'otra web' => [fn () => 'https://ejemplo.test/a.png'],
    'fichero del servidor' => [fn () => 'file:///etc/hostname'],
    'otro fichero del disco de media' => [function () {
        Storage::disk('media')->put('orphan/nota.txt', 'x');

        return 'file://'.Storage::disk('media')->path('orphan/nota.txt');
    }],
    'fuera del disco de media' => [fn () => 'file://'.Storage::disk('media')->path('').'themes/../../../.env'],
    'token de otra imagen' => [fn () => preg_replace('/token=.*/', 'token=0', uploadedMediaUrl('document'))],
    'ya incrustada' => [fn () => 'data:image/png;base64,'.INLINER_PNG],
]);

it('records the images that are missing', function () {
    $path = 'themes/'.Str::uuid().'/'.Str::uuid();
    $url = uploadedMediaUrl('document');
    Storage::disk('media')->delete(Storage::disk('media')->allFiles());

    expect(MediaAssetResolver::resolve($path, false))->toBeNull();
    inlined('<img src="'.e($url).'" alt="">');

    Log::shouldHaveReceived('warning')->with('render.media_missing', Mockery::any())->twice();
});
