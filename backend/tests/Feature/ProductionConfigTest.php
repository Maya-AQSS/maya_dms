<?php

declare(strict_types=1);

it('el navegador solo puede llamar a la API desde las apps del dominio', function (string $environment, string $origin, bool $allowed) {
    config(['cors' => configWithEnv('cors', [
        'APP_ENV' => $environment, 'CORS_REGEX_DOMAIN' => 'ceedcv', 'CORS_ADDITIONAL_ORIGINS' => null,
    ])]);

    $response = $this->getJson('/api/v1/health/live', ['Origin' => $origin]);

    expect($response->headers->get('Access-Control-Allow-Origin'))->toBe($allowed ? $origin : null);
})->with([
    ['production', 'https://dms.ceedcv', true],
    ['production', 'http://dms.ceedcv', false],
    ['production', 'http://localhost:5173', false],
    ['production', 'http://maya_dms.localhost', false],
    ['production', 'https://example.com', false],
    ['local', 'http://dms.ceedcv', true],
    ['local', 'http://localhost:5173', true],
    ['local', 'http://maya_dms.localhost', true],
]);

it('sin configurar el log, o mal configurado, se escribe en stderr', function () {
    $channels = configWithEnv('logging', ['LOG_STACK' => null])['channels'];

    expect($channels['stack']['channels'])->toBe(['stderr'])
        ->and($channels['emergency']['path'])->toBe('php://stderr');
});
