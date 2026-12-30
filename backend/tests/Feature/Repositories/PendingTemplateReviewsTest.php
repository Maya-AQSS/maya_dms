<?php

declare(strict_types=1);

use App\Models\JwtUser;
use App\Models\Template;
use App\Models\TemplateReviewer;
use App\Repositories\Contracts\TemplateRepositoryInterface;
use App\Services\Contracts\DashboardServiceInterface;
use App\Services\Contracts\TemplateServiceInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

/*
 * La bandeja de validación de plantillas parte de DB::table(), que no aplica el borrado lógico
 * de los modelos: ni las plantillas ni los revisores borrados pueden salir ni contar en ella.
 */

beforeEach(function () {
    $this->templates = app(TemplateRepositoryInterface::class);
});

/** @param array<string, int> $stagesByReviewer Revisor => etapa; todos nacen pendientes. */
function templateWithPendingReviewers(array $stagesByReviewer, string $reviewMode = 'parallel'): Template
{
    $template = Template::query()->forceCreate([
        'id' => (string) Str::uuid(),
        'name' => 'Plantilla',
        'visibility_level' => 'personal',
        'created_by' => 'owner-1',
        'status' => 'in_review',
        'review_stages' => count($stagesByReviewer),
        'review_mode' => $reviewMode,
        'delivery_deadline' => now()->addDays(3)->toDateString(),
    ]);

    foreach ($stagesByReviewer as $reviewerId => $stage) {
        TemplateReviewer::query()->create([
            'template_id' => $template->id,
            'user_id' => $reviewerId,
            'stage' => $stage,
            'status' => 'pending',
        ]);
    }

    return $template;
}

/** @return list<string> */
function inboxTemplateIds(string $reviewerId): array
{
    return test()->templates->listPendingReviewInboxForUser($reviewerId)
        ->pluck('template_id')
        ->sort()
        ->values()
        ->all();
}

it('leaves out templates deleted while in review', function () {
    $active = templateWithPendingReviewers(['reviewer-1' => 1]);
    $deleted = templateWithPendingReviewers(['reviewer-1' => 1, 'reviewer-2' => 1]);

    $this->actingAs(new JwtUser(['id' => 'owner-1', 'sub' => 'owner-1', 'permissions' => ['dms.login']]));
    expect(app(TemplateServiceInterface::class)->destroy((string) $deleted->id, 'owner-1'))->toBeTrue();

    // El borrado es lógico: las filas de template_reviewers siguen ahí, sin borrar y pendientes.
    expect(TemplateReviewer::query()->where('template_id', $deleted->id)->where('status', 'pending')->count())->toBe(2)
        ->and(inboxTemplateIds('reviewer-1'))->toBe([(string) $active->id])
        ->and(inboxTemplateIds('reviewer-2'))->toBe([])
        ->and(app(DashboardServiceInterface::class)->buildForUser('reviewer-1')->stats->templatesCritical)->toBe(1);
});

it('leaves out reviewers removed from the template', function () {
    $template = templateWithPendingReviewers(['reviewer-1' => 1, 'reviewer-2' => 2]);

    TemplateReviewer::query()->where('user_id', 'reviewer-1')->sole()->delete();

    expect(inboxTemplateIds('reviewer-1'))->toBe([])
        ->and(inboxTemplateIds('reviewer-2'))->toBe([(string) $template->id]);
});

it('ignores removed reviewers when looking for the lowest pending stage', function () {
    $template = templateWithPendingReviewers(['reviewer-1' => 1, 'reviewer-2' => 2], 'sequential');

    expect(inboxTemplateIds('reviewer-1'))->toBe([(string) $template->id])
        ->and(inboxTemplateIds('reviewer-2'))->toBe([]);

    TemplateReviewer::query()->where('user_id', 'reviewer-1')->sole()->delete();

    // Misma etapa que usa el servicio para decidir quién puede aprobar o rechazar.
    expect($this->templates->minPendingReviewStageForTemplate((string) $template->id))->toBe(2)
        ->and(inboxTemplateIds('reviewer-1'))->toBe([])
        ->and(inboxTemplateIds('reviewer-2'))->toBe([(string) $template->id]);
});
