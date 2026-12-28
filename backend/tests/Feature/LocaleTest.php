<?php

declare(strict_types=1);

use Illuminate\Support\Arr;

it('responde en el idioma del navegador', function (string $header, string $locale) {
    $this->getJson('/api/v1/health/live', ['Accept-Language' => $header])->assertOk();

    expect(app()->getLocale())->toBe($locale);
})->with([
    'valenciano, como lo pide un navegador' => ['ca-ES,ca;q=0.9,es;q=0.8', 'va'],
    'valenciano, como lo llama la app' => ['va', 'va'],
    'inglés' => ['en-US,en;q=0.9', 'en'],
    'castellano antes que valenciano' => ['es-ES,ca;q=0.5', 'es'],
    'otro idioma' => ['fr', 'es'],
]);

it('tiene todos los mensajes de validación de Laravel, con sus datos', function (string $locale) {
    $placeholders = fn (string $path): array => array_map(function (string $message): array {
        preg_match_all('/:[a-z]+/', $message, $found);

        return collect($found[0])->unique()->sort()->values()->all();
    }, Arr::dot(Arr::except(require $path, ['custom', 'attributes'])));

    expect($placeholders(lang_path("{$locale}/validation.php")))
        ->toMatchArray($placeholders(base_path('vendor/laravel/framework/src/Illuminate/Translation/lang/en/validation.php')));
})->with(['es', 'va']);
