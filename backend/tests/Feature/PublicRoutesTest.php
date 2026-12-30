<?php

declare(strict_types=1);

use Illuminate\Routing\Route;

it('solo son públicas estas rutas: todas las demás piden el token', function () {
    // También cuentan las que registra Laravel por su cuenta, fuera de api/.
    $public = collect(app('router')->getRoutes())
        ->reject(fn (Route $route): bool => in_array('jwt', $route->gatherMiddleware(), true))
        ->map(fn (Route $route): string => $route->uri())
        ->unique()
        ->values()
        ->all();

    expect($public)->toEqualCanonicalizing(['up', 'api/v1/health', 'api/v1/health/live', 'api/v1/health/ready',
        // Lleva firma: la pide una etiqueta <img>.
        'api/v1/media/{uuid}',
    ]);
    $this->postJson('/api/v1/broadcasting/auth')->assertUnauthorized();
});
