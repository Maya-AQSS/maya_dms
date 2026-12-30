<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

it('does not copy the values of a failed query to its error message', function () {
    expect(fn () => DB::select('select * from no_existe where email = ?', ['ana@example.org']))
        ->toThrow(function (QueryException $e) {
            expect($e->getMessage())->toContain('no_existe')->not->toContain('ana@example.org');
        });
});

it('masks them in every connection the app can use', function (string $connection) {
    expect(config("database.connections.{$connection}.mask_bindings_in_exception_messages"))->toBeTrue();
})->with(['pgsql', 'sqlite']);
