<?php

declare(strict_types=1);

use PHPUnit\Framework\AssertionFailedError;

/* Lanzar la suite no toca los datos ni los servicios de desarrollo. */

it('la suite se niega a usar una base que no es de pruebas antes de tocarla', function (array $connection) {
    $cached = sys_get_temp_dir().'/maya-config-'.getmypid().'.php';
    // Lo que deja `php artisan config:cache` con el .env de desarrollo.
    file_put_contents($cached, '<?php return '.var_export(array_replace_recursive(config()->all(), [
        'app' => ['env' => 'local'],
        'messaging' => ['connection' => ['user' => 'u', 'password' => 'p']],
        'database' => ['connections' => ['pgsql' => $connection]],
    ]), true).';');
    $_SERVER['APP_CONFIG_CACHE'] = $cached;

    try {
        expect(fn () => $this->refreshApplication())->toThrow(AssertionFailedError::class, '[maya_dms_db]');
    } finally {
        unset($_SERVER['APP_CONFIG_CACHE']);
        unlink($cached);
        $this->refreshApplication();
    }
})->with([
    'por nombre' => [['database' => 'maya_dms_db', 'url' => '']],
    'por DB_URL' => [['url' => 'pgsql://u:p@127.0.0.1/maya_dms_db']],
]);

it('la suite no usa los servicios de desarrollo', function () {
    expect(config('messaging.connection.host').':'.config('messaging.connection.port'))->toBe('127.0.0.1:1')
        ->and(config('database.redis.default.host').':'.config('database.redis.default.port'))->toBe('127.0.0.1:1')
        ->and(config('cache.default'))->toBe('array')
        ->and(config('queue.default'))->toBe('sync')
        // env() convierte 'null' en null; los dos significan «a ningún sitio».
        ->and(config('broadcasting.default'))->toBeIn([null, 'null'])
        ->and(config('logging.default'))->toBeIn([null, 'null']);
});
