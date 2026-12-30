<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

it('logs the exception itself, not only its message, and from the message only the first line', function () {
    $found = 0;
    $wrong = [];
    foreach (Finder::create()->files()->in(dirname(__DIR__, 3).'/app')->name('*.php') as $file) {
        // Cada llamada a Log:: que use el mensaje de una excepción la lleva también entera. En las
        // líneas siguientes a la primera, PostgreSQL cita la fila (DETAIL).
        preg_match_all('/Log::\w+\((?:[^()]++|\((?:[^()]++|\([^()]*+\))*+\))*+\)/', $file->getContents(), $calls);
        foreach ($calls[0] as $call) {
            if (! str_contains($call, "'error' => ") || ! str_contains($call, '$e->getMessage()')) {
                continue;
            }
            $found++;
            if (! str_contains($call, "'exception' => \$e") || ! str_contains($call, "'error' => strtok(\$e->getMessage(), \"\\n\")")) {
                $wrong[] = $file->getRelativePathname();
            }
        }
    }

    expect($wrong)->toBe([])->and($found)->toBeGreaterThan(5);
});
