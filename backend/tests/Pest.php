<?php

declare(strict_types=1);

use Tests\TestCase;

uses(TestCase::class)->in('Feature');

/**
 * Un fichero de configuración, leído con estas variables de entorno: así la prueba no depende de las
 * del contenedor de desarrollo. Con null, la variable no existe.
 *
 * @param  array<string, string|null>  $variables
 * @return array<string, mixed>
 */
function configWithEnv(string $file, array $variables): array
{
    $before = [$_SERVER, $_ENV];
    $process = array_map(getenv(...), array_combine(array_keys($variables), array_keys($variables)));

    foreach ($variables as $name => $value) {
        unset($_SERVER[$name], $_ENV[$name]);
        putenv($name);
        if ($value !== null) {
            $_SERVER[$name] = $value;
        }
    }

    try {
        return require config_path("{$file}.php");
    } finally {
        [$_SERVER, $_ENV] = $before;
        foreach ($process as $name => $value) {
            putenv($value === false ? $name : "{$name}={$value}");
        }
    }
}
