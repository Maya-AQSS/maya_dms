<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Contracts\DocumentPdfServiceInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\SeedsWorkingRevisions;
use Tests\TestCase;

final class ExportRateLimitTest extends TestCase
{
    use RefreshDatabase;
    use SeedsWorkingRevisions;

    public function test_all_exports_share_a_limit_per_user(): void
    {
        $this->mock(DocumentPdfServiceInterface::class)->shouldReceive('generateBytes')->andReturn('%PDF');
        $owner = $this->seedUser(['document.show']);
        $id = $this->seedDocument($owner, 'draft')['document'];

        for ($i = 0; $i < 30; $i++) {
            $this->actingAsUser($owner)->get("/api/v1/documents/{$id}/pdf")->assertOk();
        }
        $this->actingAsUser($owner)->get("/api/v1/documents/{$id}/export.docx")->assertTooManyRequests();
        $this->actingAsUser($owner)->getJson("/api/v1/documents/{$id}")->assertOk();
        $this->actingAsUser($this->seedUser(['document.show', 'dms.admin.read']))->get("/api/v1/documents/{$id}/pdf")->assertOk();
    }

    public function test_every_export_preview_and_upload_route_is_limited(): void
    {
        $unlimited = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route): bool => preg_match('#/(sample-)?pdf$|/export\.docx$|/preview$|/(media|images|cover-images)$#', $route->uri()) === 1)
            ->reject(fn ($route): bool => collect($route->gatherMiddleware())->contains(fn ($m): bool => str_starts_with((string) $m, 'throttle:')))
            ->map(fn ($route): string => $route->uri());

        $this->assertSame([], $unlimited->values()->all());
    }
}
