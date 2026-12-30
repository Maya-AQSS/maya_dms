<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Process;
use App\Models\TemplateDocumentReviewer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SeedsReviewWorkflow;
use Tests\TestCase;

/**
 * Una plantilla publicada primero sin validadores de documento y después con uno.
 */
final class DocumentOldTemplateVersionTest extends TestCase
{
    use RefreshDatabase;
    use SeedsReviewWorkflow;

    private string $owner;

    private string $reviewer;

    private string $template;

    /** Versión 1, sin validadores. */
    private string $oldVersion;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->member();
        $this->reviewer = $this->member();
        $this->template = $this->publishedTemplate($this->owner, ['visibility_level' => 'personal']);
        $this->oldVersion = $this->latestVersionId($this->template);
    }

    private function publishNextVersion(bool $withReviewer): string
    {
        $this->actingAsUser($this->owner)->postJson("/api/v1/templates/{$this->template}/new-version")->assertSuccessful();
        TemplateDocumentReviewer::query()->where('template_id', $this->template)->delete();
        if ($withReviewer) {
            TemplateDocumentReviewer::query()->forceCreate(['template_id' => $this->template, 'user_id' => $this->reviewer, 'stage' => 1]);
        }
        $this->publishTemplate($this->template, $this->owner);

        return $this->latestVersionId($this->template);
    }

    /** Publicado cuando la plantilla aún no tenía validadores. */
    private function publishedDocument(): string
    {
        $document = $this->draftDocument($this->template, $this->owner);
        $this->submitDocument($document, $this->owner);
        $this->assertHeadStatus('published', $document);

        return $document;
    }

    public function test_a_document_is_created_only_from_the_latest_version(): void
    {
        $latest = $this->publishNextVersion(withReviewer: true);
        $body = ['process_id' => Process::query()->value('id'), 'title' => 'Documento', 'template_id' => $this->template];

        $this->actingAsUser($this->owner)->postJson('/api/v1/documents', $body + ['template_version_id' => $this->oldVersion])
            ->assertUnprocessable()->assertJsonValidationErrors('template_version_id');
        $this->postJson('/api/v1/documents', $body + ['template_version_id' => $latest])->assertCreated()
            ->assertJsonPath('data.template_version_id', $latest);
        $this->postJson('/api/v1/documents', $body)->assertCreated()->assertJsonPath('data.template_version_id', $latest);
    }

    public function test_a_copy_of_an_old_document_is_reviewed_by_whom_the_template_says_now(): void
    {
        $source = $this->publishedDocument();
        $this->publishNextVersion(withReviewer: true);

        $clone = (string) $this->actingAsUser($this->owner)->postJson("/api/v1/documents/{$source}/clone")->assertSuccessful()
            ->assertJsonPath('data.template_version_id', $this->oldVersion)->json('data.id');
        $this->getJson("/api/v1/documents/{$clone}/reviewers")->assertOk()
            ->assertJsonPath('data.kind', 'document')->assertJsonPath('data.reviewers.0.id', $this->reviewer);
        $this->postJson("/api/v1/documents/{$clone}/publish", ['changelog' => 'x'])->assertUnprocessable();
        $this->submitDocument($clone, $this->owner);

        $this->assertHeadStatus('in_review', $clone);
        $this->assertDatabaseHas('document_reviews', ['document_id' => $clone, 'reviewer_id' => $this->reviewer]);

        // Haber pasado una validación no exime de la siguiente.
        $review = DB::table('document_reviews')->where('document_id', $clone)->value('id');
        $this->actingAsUser($this->reviewer)->postJson("/api/v1/documents/{$clone}/reviews/{$review}/approve")->assertOk();
        $this->assertHeadStatus('published', $clone);
        $this->actingAsUser($this->owner)->postJson("/api/v1/documents/{$clone}/new-version")->assertSuccessful();
        $this->submitDocument($clone, $this->owner);
        $this->assertHeadStatus('in_review', $clone);
    }

    public function test_a_document_published_without_reviewers_keeps_its_rules(): void
    {
        $document = $this->publishedDocument();
        $this->publishNextVersion(withReviewer: true);

        $this->actingAsUser($this->owner)->postJson("/api/v1/documents/{$document}/new-version")->assertSuccessful();
        $this->submitDocument($document, $this->owner);

        $this->assertHeadStatus('published', $document);
    }

    public function test_moving_to_an_intermediate_version_without_reviewers_does_not_skip_the_review(): void
    {
        $document = $this->publishedDocument();
        $intermediate = $this->publishNextVersion(withReviewer: false);
        $this->publishNextVersion(withReviewer: true);

        $this->actingAsUser($this->owner)->postJson("/api/v1/documents/{$document}/new-version")->assertSuccessful();
        $this->postJson("/api/v1/documents/{$document}/apply-template-migration", [
            'target_template_version_id' => $intermediate, 'migrated_blocks' => [], 'removed_blocks' => [],
        ])->assertSuccessful();
        $this->submitDocument($document, $this->owner);

        $this->assertHeadStatus('in_review', $document);
    }
}
