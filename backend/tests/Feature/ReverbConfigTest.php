<?php

declare(strict_types=1);

use Illuminate\Support\Str;

afterEach(function () {
    unset($_SERVER['CORS_REGEX_DOMAIN']);
});

it('Reverb solo admite las SPAs del dominio', function (string $origin, bool $allowed) {
    $_SERVER['CORS_REGEX_DOMAIN'] = 'ceedcv'; // el de producción
    $patterns = (require config_path('reverb.php'))['apps']['apps'][0]['allowed_origins'];

    // Lo que compara Reverb: el host de la cabecera Origin.
    expect(Str::is($patterns, parse_url($origin, PHP_URL_HOST)))->toBe($allowed);
})->with([
    ['https://dms.ceedcv', true],
    ['http://localhost:5173', true],
    ['https://example.com', false],
    ['https://ceedcv.example.com', false],
]);

it('Reverb lleva las credenciales de Redis cuando escala', function () {
    expect(config('reverb.servers.reverb.scaling.server'))->toHaveKeys(['username', 'password']);
});

it('en los canales de Reverb solo emite el servidor, y con un límite por conexión', function () {
    expect(config('reverb.apps.apps.0.accept_client_events_from'))->toBe('none')
        ->and(config('reverb.apps.apps.0.rate_limiting.enabled'))->toBeTrue();
});
