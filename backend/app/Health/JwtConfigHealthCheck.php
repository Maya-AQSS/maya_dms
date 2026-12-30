<?php

declare(strict_types=1);

namespace App\Health;

use Maya\Http\Health\HealthCheck;

/**
 * Sin una de estas variables la API arranca, pero nadie puede entrar: el pod no debe darse por listo.
 */
final class JwtConfigHealthCheck implements HealthCheck
{
    private const array VARIABLES = [
        'JWKS_URL' => 'auth.jwks_url',
        'JWT_ISSUER' => 'auth.jwt_issuer',
        'JWT_AUDIENCE' => 'auth.jwt_audience',
    ];

    public function name(): string
    {
        return 'jwt';
    }

    public function check(): array
    {
        $missing = array_keys(array_filter(self::VARIABLES, fn (string $key): bool => blank(config($key))));

        return $missing === []
            ? ['status' => 'ok']
            : ['status' => 'error', 'message' => implode(', ', $missing).' not configured'];
    }
}
