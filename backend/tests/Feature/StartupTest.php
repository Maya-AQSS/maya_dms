<?php

declare(strict_types=1);

use App\Providers\AppServiceProvider;
use Illuminate\Encryption\MissingAppKeyException;

/** Arranca la app como en un pod: en producción y con esta configuración. */
function bootInProduction(array $config): void
{
    config($config + [
        'app.key' => 'base64:'.base64_encode(str_repeat('k', 32)),
        'broadcasting.default' => 'reverb',
        'reverb.apps.apps.0.secret' => 'secreto',
    ]);
    app()->detectEnvironment(fn (): string => 'production');
    app()->forgetInstance('encrypter');

    (new AppServiceProvider(app()))->boot();
}

it('no arranca sin una clave de cifrado válida', function (?string $key, string $exception) {
    expect(fn () => bootInProduction(['app.key' => $key]))->toThrow($exception);
})->with([
    'sin definir' => [null, MissingAppKeyException::class],
    'vacía' => ['', MissingAppKeyException::class],
    'solo el prefijo' => ['base64:', RuntimeException::class],
]);

it('no arranca sin el secreto de Reverb', function (?string $secret) {
    expect(fn () => bootInProduction(['reverb.apps.apps.0.secret' => $secret]))
        ->toThrow(RuntimeException::class, 'REVERB_APP_SECRET');
})->with([null, '', ' ']);

it('arranca con sus claves, y sin la de Reverb si no lo usa', function (array $config) {
    expect(fn () => bootInProduction($config))->not->toThrow(Throwable::class);
})->with([
    'con todas' => [[]],
    // La construcción de la imagen (Dockerfile.prod).
    'sin Reverb' => [['broadcasting.default' => 'log', 'reverb.apps.apps.0.secret' => null]],
]);
