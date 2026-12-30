<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\SeedsReviewWorkflow;
use Tests\TestCase;

final class FavoritesHttpTest extends TestCase
{
    use RefreshDatabase;
    use SeedsReviewWorkflow;

    public function test_favorites_are_personal_and_only_of_what_can_be_seen(): void
    {
        [$owner, $other] = [$this->member(), $this->member()];
        $template = $this->publishedTemplate($owner, ['visibility_level' => 'personal']);
        $document = $this->draftDocument($template, $owner);
        $version = $this->latestVersionId($template);
        $favorites = fn (string $user): array => $this->actingAsUser($user)->getJson('/api/v1/favorites')->assertOk()->json('data');

        $this->actingAsUser($owner)->postJson("/api/v1/favorites/templates/{$version}")->assertNoContent();
        $this->postJson("/api/v1/favorites/documents/{$document}")->assertNoContent();
        $this->actingAsUser($other)->postJson("/api/v1/favorites/templates/{$version}")->assertForbidden();
        $this->assertContains($this->postJson("/api/v1/favorites/documents/{$document}")->status(), [403, 404]);

        $this->assertStringContainsString($version, json_encode($favorites($owner)));
        $this->assertStringContainsString($document, json_encode($favorites($owner)));
        $this->assertSame([], array_merge(...array_values($favorites($other))));

        $this->actingAsUser($owner)->deleteJson("/api/v1/favorites/templates/{$version}")->assertNoContent();
        $this->deleteJson("/api/v1/favorites/documents/{$document}")->assertNoContent();
        $this->assertSame([], array_merge(...array_values($favorites($owner))));
    }
}
