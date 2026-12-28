<?php

declare(strict_types=1);

use App\Repositories\Eloquent\UserProfileRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('findById returns only the requested user, under a 500 ms timeout', function () {
    DB::table('users')->insert([
        ['id' => 'user-1', 'email' => 'uno@test.local', 'name' => 'Uno'],
        ['id' => 'user-2', 'email' => 'dos@test.local', 'name' => 'Dos'],
    ]);
    $queries = [];
    DB::listen(function ($q) use (&$queries) {
        $queries[] = $q->sql;
    });

    $repository = new UserProfileRepository;

    expect($repository->findById('user-2'))->toMatchArray(['email' => 'dos@test.local'])
        ->and($queries[0])->toBe('SET LOCAL statement_timeout = 500')
        ->and($repository->findById('no-existe'))->toBeNull();
});
