<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\BuildsTestJwt;

/*
| El almacén `array` de los tests guarda los valores tal cual, así que un objeto en caché
| pasaría desapercibido. Aquí se serializa como hace Redis, con `serializable_classes` en
| false: un objeto volvería como __PHP_Incomplete_Class.
*/

uses(RefreshDatabase::class, BuildsTestJwt::class);

const CACHE_USER = 'usr_cache_serialization';

function cacheB64Url(string $bytes): string
{
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}

beforeEach(function () {
    config([
        'cache.default' => 'array',
        'cache.stores.array.serialize' => true,
        'auth.jwt_issuer' => 'test-issuer',
        'auth.jwt_audience' => 'test-audience',
        'auth.jwks_url' => 'https://idp.test/jwks',
    ]);
    Cache::forgetDriver('array');

    [$privatePem, $publicPem] = $this->generateRsaKeyPairForTests();
    $rsa = openssl_pkey_get_details(openssl_pkey_get_public($publicPem))['rsa'];

    Http::preventStrayRequests();
    Http::fake(['https://idp.test/jwks' => Http::response(['keys' => [[
        'kid' => 'kid-cache',
        'kty' => 'RSA',
        'use' => 'sig',
        'alg' => 'RS256',
        'n' => cacheB64Url($rsa['n']),
        'e' => cacheB64Url($rsa['e']),
    ]]])]);

    $this->withToken($this->buildJwtForSub($privatePem, $publicPem, 'kid-cache', CACHE_USER));

    DB::table('users')->insert(['id' => CACHE_USER, 'email' => 'cache@test.local', 'name' => 'Caché']);
    DB::table('study_types')->insert(['id' => 'ST1', 'code' => 'ESPA', 'name' => 'ESPA']);
    DB::table('studies')->insert(['id' => 'S1', 'code' => 'DAW', 'name' => 'DAW', 'study_type_id' => 'ST1']);
    DB::table('course_modules')->insert(['id' => 'M1', 'code' => 'DWES', 'name' => 'Servidor', 'study_id' => 'S1']);
    DB::table('teams')->insert(['id' => 'T1', 'code' => 'INF', 'name' => 'Informática', 'is_department' => true]);
    DB::table('user_study_types')->insert(['id' => 'ust1', 'user_id' => CACHE_USER, 'study_type_id' => 'ST1']);
    DB::table('user_studies')->insert(['id' => 'us1', 'user_id' => CACHE_USER, 'study_id' => 'S1']);
    DB::table('user_course_modules')->insert(['id' => 'ucm1', 'user_id' => CACHE_USER, 'module_id' => 'M1']);
    DB::table('team_members')->insert(['id' => 'tm1', 'user_id' => CACHE_USER, 'team_id' => 'T1', 'role' => 'member']);
    DB::table('user_resolved_permissions')->insert(['user_id' => CACHE_USER, 'permission_slug' => 'dms.login']);
});

it('serves the same response from a serializing cache', function (string $uri, array $cachedKeys) {
    $first = $this->getJson($uri)->assertOk()->json();

    foreach ($cachedKeys as $key) {
        expect(Cache::has($key))->toBeTrue("No se ha guardado {$key} en caché");
    }

    expect($this->getJson($uri)->assertOk()->json())->toBe($first);
})->with([
    'perfil' => ['/api/v1/me', ['jwks_keys', 'user_profile:'.CACHE_USER, 'user_permission_slugs:'.CACHE_USER]],
    'contexto académico' => ['/api/v1/me/academic-context', ['perm:'.CACHE_USER.':dms.login', 'me_academic_detailed:'.CACHE_USER]],
    'idiomas' => ['/api/v1/languages', ['jwks_keys']],
]);

it('stores no PHP objects in the cache', function () {
    foreach (['/api/v1/me', '/api/v1/me/academic-context', '/api/v1/languages'] as $uri) {
        $this->getJson($uri)->assertOk();
    }

    $stored = Cache::getStore()->all(false);

    expect($stored)->not->toBeEmpty();
    foreach ($stored as $key => $item) {
        expect($item['value'])->not->toMatch('/(^|[;{])[OCE]:\d+:"/', "Hay un objeto en {$key}");
    }
});
