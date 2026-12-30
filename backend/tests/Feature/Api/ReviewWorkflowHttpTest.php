<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\DocumentBlock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\SeedsReviewWorkflow;
use Tests\TestCase;

/**
 * El ciclo de validación por HTTP: quién aprueba, en qué orden y cuándo se publica.
 */
final class ReviewWorkflowHttpTest extends TestCase
{
    use RefreshDatabase;
    use SeedsReviewWorkflow;

    public function test_a_document_is_published_only_after_the_last_approval(): void
    {
        [$first, $second] = [$this->member(), $this->member()];
        ['document' => $document, 'reviews' => $reviews] = $this->documentInReview([$first, $second]);

        $this->actingAsUser($first)->postJson("/api/v1/documents/{$document}/reviews/{$reviews[$first]}/approve")->assertOk();
        $this->assertHeadStatus('in_review', $document);

        $this->actingAsUser($second)->postJson("/api/v1/documents/{$document}/reviews/{$reviews[$second]}/approve")->assertOk();
        $this->assertHeadStatus('published', $document);
    }

    /** @return array<string, array{string, array<string, string>}> */
    public static function reviewActions(): array
    {
        return ['aprobar' => ['approve', []], 'rechazar' => ['reject', ['rejection_reason' => 'Faltan datos']]];
    }

    /** @param array<string, string> $body */
    #[DataProvider('reviewActions')]
    public function test_a_reviewer_cannot_act_on_the_review_of_another(string $action, array $body): void
    {
        [$first, $second] = [$this->member(), $this->member()];
        ['document' => $document, 'reviews' => $reviews] = $this->documentInReview([$first, $second]);

        $this->actingAsUser($first)->postJson("/api/v1/documents/{$document}/reviews/{$reviews[$second]}/{$action}", $body)->assertForbidden();

        $this->assertDatabaseHas('document_reviews', ['id' => $reviews[$second], 'status' => 'pending']);
    }

    public function test_a_review_is_processed_once(): void
    {
        [$first, $second] = [$this->member(), $this->member()];
        ['document' => $document, 'reviews' => $reviews] = $this->documentInReview([$first, $second]);
        $url = "/api/v1/documents/{$document}/reviews/{$reviews[$first]}";

        $this->actingAsUser($first)->postJson("{$url}/approve")->assertOk();
        $this->postJson("{$url}/reject", ['rejection_reason' => 'Me lo he pensado'])->assertUnprocessable();
        $this->postJson("{$url}/approve")->assertUnprocessable();

        $this->assertDatabaseHas('document_reviews', ['id' => $reviews[$first], 'status' => 'approved']);
    }

    public function test_sequential_document_reviews_follow_the_stage_order(): void
    {
        [$first, $second] = [$this->member(), $this->member()];
        ['document' => $document, 'reviews' => $reviews] = $this->documentInReview([$first, $second], 'sequential');

        $this->actingAsUser($second)->postJson("/api/v1/documents/{$document}/reviews/{$reviews[$second]}/approve")->assertUnprocessable();

        $this->assertDatabaseHas('document_reviews', ['id' => $reviews[$second], 'status' => 'pending']);
    }

    public function test_rejecting_needs_a_reason_and_leaves_the_document_rejected(): void
    {
        $reviewer = $this->member();
        ['document' => $document, 'reviews' => $reviews] = $this->documentInReview([$reviewer]);
        $url = "/api/v1/documents/{$document}/reviews/{$reviews[$reviewer]}/reject";

        $this->actingAsUser($reviewer)->postJson($url)->assertUnprocessable()->assertJsonValidationErrors('rejection_reason');
        $this->assertHeadStatus('in_review', $document);

        $this->postJson($url, ['rejection_reason' => 'Faltan datos'])->assertOk();
        $this->assertHeadStatus('rejected', $document);
    }

    public function test_a_pending_approval_does_not_count_after_a_rejection(): void
    {
        [$first, $second] = [$this->member(), $this->member()];
        ['document' => $document, 'reviews' => $reviews] = $this->documentInReview([$first, $second]);

        $this->actingAsUser($first)->postJson("/api/v1/documents/{$document}/reviews/{$reviews[$first]}/reject", ['rejection_reason' => 'Faltan datos'])->assertOk();
        $this->actingAsUser($second)->postJson("/api/v1/documents/{$document}/reviews/{$reviews[$second]}/approve")->assertNotFound();

        $this->assertHeadStatus('rejected', $document);
    }

    public function test_the_owner_cannot_publish_with_pending_reviews(): void
    {
        ['owner' => $owner, 'document' => $document] = $this->documentInReview([$this->member()]);

        $this->actingAsUser($owner)->postJson("/api/v1/documents/{$document}/publish", ['changelog' => 'Sin esperar'])->assertUnprocessable();

        $this->assertHeadStatus('in_review', $document);
    }

    public function test_nobody_edits_a_document_while_it_is_in_review(): void
    {
        ['owner' => $owner, 'document' => $document] = $this->documentInReview([$this->member()]);
        $block = (string) DB::table('document_blocks')->where('document_id', $document)->value('id');

        $this->actingAsUser($owner)->patchJson("/api/v1/documents/{$document}", ['title' => 'Cambiado'])->assertForbidden();
        $this->putJson("/api/v1/documents/{$document}/blocks/{$block}", ['content' => $this->paragraph('Tarde')])->assertForbidden();
    }

    public function test_a_document_with_an_empty_mandatory_block_is_not_submitted(): void
    {
        $owner = $this->member();
        $document = $this->draftDocument($this->publishedTemplate($owner, documentReviewers: [$this->member()]), $owner);
        DocumentBlock::query()->where('document_id', $document)->update(['content' => null, 'is_filled' => false]);

        $this->actingAsUser($owner)->postJson("/api/v1/documents/{$document}/submit", ['changelog' => 'Con un hueco'])->assertUnprocessable();

        $this->assertHeadStatus('draft', $document);
    }

    public function test_publishing_delegating_and_sharing_belong_to_the_owner(): void
    {
        [$owner, $collaborator] = [$this->member(), $this->member()];
        $document = $this->draftDocument($this->publishedTemplate($owner), $owner);
        $url = "/api/v1/documents/{$document}";

        $this->actingAsUser($owner)->postJson("{$url}/shares", ['user_id' => $collaborator, 'permission' => 'edit'])->assertCreated();
        $this->assertDatabaseHas('document_shares', ['document_id' => $document, 'user_id' => $collaborator, 'permission' => 'edit']);

        $this->actingAsUser($collaborator)->postJson("{$url}/publish", ['changelog' => 'x'])->assertForbidden();
        $this->postJson("{$url}/delegate", ['new_owner_id' => $collaborator])->assertForbidden();
        $this->postJson("{$url}/shares", ['user_id' => $collaborator, 'permission' => 'edit'])->assertForbidden();
        $this->deleteJson("{$url}/shares/{$owner}")->assertForbidden();

        $this->actingAsUser($owner)->deleteJson("{$url}/shares/{$collaborator}")->assertNoContent();
        $this->assertDatabaseMissing('document_shares', ['document_id' => $document, 'user_id' => $collaborator]);
        $this->postJson("{$url}/delegate", ['new_owner_id' => $collaborator])->assertOk();
        $this->actingAsUser($collaborator)->postJson("{$url}/delegate", ['new_owner_id' => $owner])->assertOk();
    }

    public function test_only_an_edit_share_lets_a_collaborator_change_a_block(): void
    {
        $owner = $this->member();
        [$editor, $reader] = [
            $this->seedUser(['document.show', 'document.create', 'block.update']),
            $this->seedUser(['document.show', 'document.create', 'block.update']),
        ];
        $document = $this->draftDocument($this->publishedTemplate($owner), $owner);
        $this->actingAsUser($owner)->postJson("/api/v1/documents/{$document}/shares", ['user_id' => $editor, 'permission' => 'edit'])->assertCreated();
        $this->postJson("/api/v1/documents/{$document}/shares", ['user_id' => $reader, 'permission' => 'read'])->assertCreated();
        $url = "/api/v1/documents/{$document}/blocks/".DB::table('document_blocks')->where('document_id', $document)->value('id');

        $this->actingAsUser($reader)->putJson($url, ['content' => $this->paragraph('Del lector')])->assertForbidden();
        $this->actingAsUser($editor)->putJson($url, ['content' => $this->paragraph('Del editor')])->assertOk();

        $this->assertStringContainsString('Del editor', (string) DB::table('document_blocks')->where('document_id', $document)->value('content'));
    }

    public function test_a_template_is_published_after_the_last_approval_and_in_stage_order(): void
    {
        [$owner, $first, $second] = [$this->member(), $this->member(), $this->member()];
        $template = $this->draftTemplate($owner, ['review_mode' => 'sequential'], [$first, $second], [$this->member()]);
        $url = "/api/v1/templates/{$template}";
        $this->actingAsUser($owner)->postJson("{$url}/submit-review", ['changelog' => 'Envío a validación'])->assertOk();

        $this->actingAsUser($second)->postJson("{$url}/approve-review")->assertUnprocessable();
        $this->postJson("{$url}/reject-review")->assertUnprocessable();
        $this->postJson("{$url}/publish", ['changelog' => 'Fuera de turno'])->assertUnprocessable();
        $this->actingAsUser($first)->postJson("{$url}/approve-review")->assertOk();
        $this->assertHeadStatus('in_review', $template);

        $this->actingAsUser($second)->postJson("{$url}/approve-review")->assertOk();
        $this->assertHeadStatus('published', $template);
    }

    /** Publicada una plantilla personal, o un documento basado en ella, el validador deja de verlos. */
    public function test_the_last_approval_publishes_even_if_the_reviewer_stops_seeing_it(): void
    {
        [$owner, $reviewer] = [$this->member(), $this->member()];
        $template = $this->draftTemplate($owner, ['visibility_level' => 'personal'], [$reviewer]);
        $this->actingAsUser($owner)->postJson("/api/v1/templates/{$template}/submit-review", ['changelog' => 'Envío'])->assertOk();

        $this->actingAsUser($reviewer)->postJson("/api/v1/templates/{$template}/approve-review")->assertOk();
        $this->assertHeadStatus('published', $template);

        ['document' => $document, 'reviews' => $reviews] = $this->documentInReview([$reviewer], templateAttributes: ['visibility_level' => 'personal']);

        $this->actingAsUser($reviewer)->postJson("/api/v1/documents/{$document}/reviews/{$reviews[$reviewer]}/approve")->assertOk();
        $this->assertHeadStatus('published', $document);
        $this->assertNull(DB::table('entity_versions')->where('id', $this->headVersionId($document))->value('changelog'));
    }

    public function test_a_resubmitted_template_shows_what_was_sent_before(): void
    {
        [$owner, $reviewer] = [$this->member(), $this->member()];
        $template = $this->draftTemplate($owner, [], [$reviewer], [$reviewer]);
        $url = "/api/v1/templates/{$template}";
        $this->actingAsUser($owner)->postJson("{$url}/submit-review", ['changelog' => 'Primer envío'])->assertOk();
        $this->actingAsUser($reviewer)->postJson("{$url}/reject-review")->assertOk();
        $block = (string) DB::table('template_blocks')->where('template_id', $template)->value('id');
        $this->actingAsUser($owner)->putJson("/api/v1/blocks/{$block}", ['title' => 'Corregido'])->assertOk();

        $this->postJson("{$url}/submit-review", ['changelog' => 'Segundo envío'])->assertOk();

        $this->actingAsUser($reviewer)->getJson($url)->assertOk()
            ->assertJsonPath('data.blocks_at_previous_submission.0.title', 'Bloque 0');
    }

    public function test_a_rejected_draft_with_a_published_version_can_be_discarded(): void
    {
        $reviewer = $this->member();
        ['owner' => $owner, 'document' => $document, 'reviews' => $reviews] = $this->documentInReview([$reviewer]);
        $this->actingAsUser($reviewer)->postJson("/api/v1/documents/{$document}/reviews/{$reviews[$reviewer]}/approve")->assertOk();
        $this->actingAsUser($owner)->postJson("/api/v1/documents/{$document}/new-version")->assertOk();
        $this->submitDocument($document, $owner);
        $review = (string) DB::table('document_reviews')->where('document_id', $document)->value('id');
        $this->actingAsUser($reviewer)->postJson("/api/v1/documents/{$document}/reviews/{$review}/reject", ['rejection_reason' => 'Faltan datos'])->assertOk();

        $this->actingAsUser($owner)->deleteJson("/api/v1/documents/{$document}")->assertSuccessful();
        $this->assertHeadStatus('published', $document);

        $template = $this->draftTemplate($owner, [], [$reviewer], [$reviewer]);
        foreach (['submit-review' => $owner, 'approve-review' => $reviewer, 'new-version' => $owner] as $action => $actor) {
            $this->actingAsUser($actor)->postJson("/api/v1/templates/{$template}/{$action}", ['changelog' => 'Ciclo 1'])->assertOk();
        }
        $this->actingAsUser($owner)->postJson("/api/v1/templates/{$template}/submit-review", ['changelog' => 'Ciclo 2'])->assertOk();
        $this->actingAsUser($reviewer)->postJson("/api/v1/templates/{$template}/reject-review")->assertOk();

        $this->actingAsUser($owner)->deleteJson("/api/v1/templates/{$template}")->assertSuccessful();
        $this->assertHeadStatus('published', $template);
    }

    /** Decidido el 30-12-2026: manda la lista de validadores, esté o no en ella el titular. */
    public function test_the_owner_validates_their_own_document_when_listed(): void
    {
        $owner = $this->member();
        $document = $this->draftDocument($this->publishedTemplate($owner, documentReviewers: [$owner]), $owner);
        $this->submitDocument($document, $owner);
        $this->assertHeadStatus('in_review', $document);
        $review = (string) DB::table('document_reviews')->where('document_id', $document)->value('id');

        $this->actingAsUser($owner)->postJson("/api/v1/documents/{$document}/reviews/{$review}/approve")->assertOk();

        $this->assertHeadStatus('published', $document);
    }

    public function test_only_who_is_listed_validates_a_document(): void
    {
        [$reviewer, $collaborator] = [$this->member(), $this->member()];
        ['owner' => $owner, 'document' => $document, 'reviews' => $reviews] = $this->documentInReview([$reviewer]);
        $url = "/api/v1/documents/{$document}";
        $this->actingAsUser($owner)->postJson("{$url}/shares", ['user_id' => $collaborator, 'permission' => 'edit'])->assertCreated();

        foreach ([$owner, $collaborator] as $notListed) {
            foreach (self::reviewActions() as [$action, $body]) {
                $this->actingAsUser($notListed)->postJson("{$url}/reviews/{$reviews[$reviewer]}/{$action}", $body)->assertForbidden();
            }
        }
        $this->assertHeadStatus('in_review', $document);

        // Quien recibe el documento sigue siendo su validador.
        $this->actingAsUser($owner)->postJson("{$url}/delegate", ['new_owner_id' => $reviewer])->assertOk();
        $this->actingAsUser($reviewer)->postJson("{$url}/reviews/{$reviews[$reviewer]}/approve")->assertOk();
        $this->assertHeadStatus('published', $document);
    }
}
