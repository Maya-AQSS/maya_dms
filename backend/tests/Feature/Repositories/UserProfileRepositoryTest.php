<?php

declare(strict_types=1);

use App\Repositories\Eloquent\UserProfileRepository;
use App\Support\StatementTimeout;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

it('findById returns only the requested user', function () {
    DB::table('users')->insert([
        ['id' => 'user-1', 'email' => 'uno@test.local', 'name' => 'Uno'],
        ['id' => 'user-2', 'email' => 'dos@test.local', 'name' => 'Dos'],
    ]);

    expect((new UserProfileRepository)->findById('user-2'))->toMatchArray(['email' => 'dos@test.local'])
        ->and((new UserProfileRepository)->findById('no-existe'))->toBeNull();
});

it('findTeamsByUserId returns only the teams of the requested user', function () {
    foreach (['user-1' => 'Equipo uno', 'user-2' => 'Equipo dos'] as $userId => $name) {
        $teamId = (string) Str::uuid();
        DB::table('teams')->insert(['id' => $teamId, 'code' => substr($userId, -1), 'name' => $name, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('team_members')->insert(['id' => (string) Str::uuid(), 'team_id' => $teamId, 'user_id' => $userId, 'role' => 'member']);
    }

    expect(array_column((new UserProfileRepository)->findTeamsByUserId('user-2'), 'name'))->toBe(['Equipo dos']);
});

it('limits every profile query to 500 ms', function (string $method) {
    $queries = [];
    DB::listen(function ($query) use (&$queries) {
        $queries[] = $query->sql;
    });

    (new UserProfileRepository)->{$method}('user-1');

    expect($queries)->toHaveCount(4)
        ->and($queries[1])->toBe('SET LOCAL statement_timeout = 500')
        ->and($queries[2])->toStartWith('select');
})->with(['findById', 'findStudyTypeIdsByUserId', 'findStudyIdsByUserId', 'findModuleIdsByUserId', 'findTeamsByUserId']);

it('does not leave the limit on the outer transaction', function () {
    $limit = fn () => DB::selectOne('SHOW statement_timeout')->statement_timeout;
    $before = $limit();

    expect(StatementTimeout::run(500, $limit))->toBe('500ms')->and($limit())->toBe($before);

    expect(fn () => StatementTimeout::run(20, fn () => DB::select('select pg_sleep(1)')))->toThrow(QueryException::class);
    expect($limit())->toBe($before);
});
