<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Document;
use App\Models\Template;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\SeedsWorkingRevisions;
use Tests\TestCase;

/**
 * Qué pasa al enviar un documento según los validadores guardados en la versión de su plantilla.
 */
final class DocumentReviewersSnapshotTest extends TestCase
{
    use RefreshDatabase;
    use SeedsWorkingRevisions;

    /**
     * @param  array<string, mixed>  $reviewers
     */
    private function submitWith(array $reviewers, bool $hasCurrentReviewer = true): TestResponse
    {
        $owner = $this->seedUser(['document.show']);
        $doc = $this->seedDocument($owner, 'draft', published: false);
        $templateId = $doc['template']['template'];
        $versionId = $this->seedPublishedVersion(Template::class, $templateId, $owner, [
            'template' => ['name' => 'Plantilla', 'status' => 'published'],
            'blocks' => [['id' => $doc['template']['block'], 'block_type' => 'content', 'block_state' => 'editable', 'sort_order' => 1]],
            'reviewers' => $reviewers,
        ], 2);
        Document::query()->withoutGlobalScopes()->findOrFail($doc['document'])->update(['template_version_id' => $versionId]);
        if ($hasCurrentReviewer) {
            DB::table('template_document_reviewers')->insert(['template_id' => $templateId, 'user_id' => $this->seedUser(), 'stage' => 1]);
        }

        return $this->actingAsUser($owner)->postJson("/api/v1/documents/{$doc['document']}/submit", ['changelog' => 'envío']);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function unreadableReviewers(): array
    {
        return [
            'falta la lista' => [['template_reviewers' => []]],
            'filas sin usuario' => [['document_reviewers' => [['stage' => 1]]]],
            'no es una lista' => [['document_reviewers' => 'x']],
        ];
    }

    /** @param array<string, mixed> $reviewers */
    #[DataProvider('unreadableReviewers')]
    public function test_unreadable_reviewers_do_not_publish_without_review(array $reviewers): void
    {
        Log::spy();

        $this->submitWith($reviewers)->assertOk()->assertJsonPath('data.status', 'in_review');

        Log::shouldHaveReceived('error')->withArgs(fn (string $message): bool => $message === 'document.reviewers_snapshot_unreadable');
    }

    /** @param array<string, mixed> $reviewers */
    #[DataProvider('unreadableReviewers')]
    public function test_nothing_is_published_if_nobody_knows_who_reviews_it(array $reviewers): void
    {
        $this->submitWith($reviewers, hasCurrentReviewer: false)->assertUnprocessable()->assertJsonValidationErrors('reviews');

        $document = Document::query()->withoutGlobalScopes()->sole();
        $this->assertSame('draft', $document->status);
        $this->postJson("/api/v1/documents/{$document->id}/publish", ['changelog' => 'x'])->assertUnprocessable();
        $this->getJson("/api/v1/documents/{$document->id}/reviewers")->assertOk()->assertJsonPath('data.reviewers', []);
    }

    public function test_an_empty_list_means_no_reviewers(): void
    {
        $this->submitWith(['document_reviewers' => []])->assertOk()->assertJsonPath('data.status', 'published');
    }
}
