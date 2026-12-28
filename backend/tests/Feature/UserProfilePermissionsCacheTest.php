<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\SeedsWorkingRevisions;
use Tests\TestCase;

final class UserProfilePermissionsCacheTest extends TestCase
{
    use RefreshDatabase;
    use SeedsWorkingRevisions;

    public function test_a_momentary_failure_does_not_leave_the_user_without_permissions(): void
    {
        $user = $this->seedUser(['document.show']);

        Schema::rename('user_resolved_permissions', 'averiada');
        $this->actingAsUser($user)->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.permissions', []);
        Schema::rename('averiada', 'user_resolved_permissions');

        $this->actingAsUser($user)->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.permissions', ['dms.login', 'document.show']);
    }
}
