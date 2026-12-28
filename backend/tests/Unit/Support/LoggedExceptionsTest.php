<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

it('logs the exception itself, not only its message', function () {
    $withoutTrace = [];
    foreach (Finder::create()->files()->in(dirname(__DIR__, 3).'/app')->name('*.php') as $file) {
        // Cada llamada a Log:: que use el mensaje de una excepción la lleva también entera.
        preg_match_all('/Log::\w+\((?:[^()]++|\((?:[^()]++|\([^()]*+\))*+\))*+\)/', $file->getContents(), $calls);
        foreach ($calls[0] as $call) {
            if (str_contains($call, "'error' => \$e->getMessage()") && ! str_contains($call, "'exception' => \$e")) {
                $withoutTrace[] = $file->getRelativePathname();
            }
        }
    }

    expect($withoutTrace)->toBe([]);
});
