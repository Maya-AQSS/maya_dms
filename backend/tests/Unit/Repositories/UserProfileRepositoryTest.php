<?php

declare(strict_types=1);

use App\Repositories\Eloquent\UserProfileRepository;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Escenario 1 (Consulta filtrada por usuario): en
 *   tests/Feature/Repositories/UserProfileRepositoryFindByIdTest.php, contra la base.
 *
 * Escenario 4 (Prohibición de JOIN sin filtro):
 *   Verifica que findTeamsByUserId SIEMPRE incluya filtro de user_id en el JOIN.
 */
uses(TestCase::class);

beforeEach(function () {
    $this->repository = new UserProfileRepository;
});

it('findTeamsByUserId always includes user_id filter in JOIN', function () {
    $mockQuery = Mockery::mock();
    $mockQuery->shouldReceive('join')
        ->once()
        ->with('teams', 'teams.id', '=', 'team_members.team_id')
        ->andReturnSelf();
    $mockQuery->shouldReceive('where')
        ->once()
        ->with('team_members.user_id', '=', 'user-123')
        ->andReturnSelf();
    $mockQuery->shouldReceive('whereNull')
        ->once()
        ->with('teams.deleted_at')
        ->andReturnSelf();
    $mockQuery->shouldReceive('select')
        ->once()
        ->andReturnSelf();
    $mockQuery->shouldReceive('get')
        ->once()
        ->andReturn(collect([]));

    DB::shouldReceive('table')
        ->once()
        ->with('team_members')
        ->andReturn($mockQuery);

    $mockConnection = Mockery::mock();
    $mockConnection->shouldReceive('getDriverName')->andReturn('sqlite');
    DB::shouldReceive('connection')->andReturn($mockConnection);

    $result = $this->repository->findTeamsByUserId('user-123');

    expect($result)->toBe([]);
});
