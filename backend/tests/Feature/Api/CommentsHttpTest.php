<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\SeedsReviewWorkflow;
use Tests\TestCase;

/**
 * Los comentarios de una revisión: quién los lee, quién los cambia y cuándo cuentan como leídos.
 */
final class CommentsHttpTest extends TestCase
{
    use RefreshDatabase;
    use SeedsReviewWorkflow;

    /**
     * Documento o plantilla en revisión, con un comentario del validador en su primer bloque.
     *
     * @return array{owner: string, reviewer: string, url: string, block: string, comment: string}
     */
    private function commented(string $kind): array
    {
        $reviewer = $this->member();
        if ($kind === 'documents') {
            ['owner' => $owner, 'document' => $id] = $this->documentInReview([$reviewer], templateAttributes: ['visibility_level' => 'personal']);
        } else {
            $owner = $this->member();
            $id = $this->draftTemplate($owner, ['visibility_level' => 'personal'], [$reviewer]);
            $this->actingAsUser($owner)->postJson("/api/v1/templates/{$id}/submit-review", ['changelog' => 'Envío'])->assertOk();
        }
        $url = "/api/v1/{$kind}/{$id}/comments";
        $block = (string) DB::table($kind === 'documents' ? 'document_blocks' : 'template_blocks')
            ->where($kind === 'documents' ? 'document_id' : 'template_id', $id)->value('id');
        $comment = (string) $this->actingAsUser($reviewer)->postJson($url, ['body' => 'Revisar', 'blockable_id' => $block])->assertCreated()->json('data.id');

        return ['owner' => $owner, 'reviewer' => $reviewer, 'url' => $url, 'block' => $block, 'comment' => $comment];
    }

    /** @return array<string, array{string}> */
    public static function kinds(): array
    {
        return ['documento' => ['documents'], 'plantilla' => ['templates']];
    }

    #[DataProvider('kinds')]
    public function test_only_the_author_edits_a_comment_and_the_previous_text_is_kept(string $kind): void
    {
        ['owner' => $owner, 'reviewer' => $reviewer, 'comment' => $comment] = $this->commented($kind);
        $url = "/api/v1/comments/{$comment}";

        $this->actingAsUser($owner)->putJson($url, ['body' => 'Del titular'])->assertForbidden();
        $this->actingAsUser($reviewer)->putJson($url, ['body' => 'Corregido'])->assertOk()->assertJsonPath('data.body', 'Corregido');

        $this->actingAsUser($owner)->getJson($url)->assertOk()->assertJsonPath('data.body', 'Corregido');
        $this->assertDatabaseHas('comment_edits', ['comment_id' => $comment, 'previous_body' => 'Revisar', 'edited_by' => $reviewer]);
    }

    #[DataProvider('kinds')]
    public function test_someone_without_access_neither_reads_nor_changes_a_comment(string $kind): void
    {
        ['url' => $url, 'comment' => $comment] = $this->commented($kind);

        $this->actingAsUser($this->member());

        $this->getJson($url)->assertStatus($kind === 'documents' ? 404 : 403);
        $this->getJson("/api/v1/comments/{$comment}")->assertNotFound();
        $this->putJson("/api/v1/comments/{$comment}", ['body' => 'Ajeno'])->assertNotFound();
        $this->postJson("/api/v1/comments/{$comment}/read")->assertNotFound();
        $this->deleteJson("/api/v1/comments/{$comment}")->assertNotFound();
        $this->assertDatabaseHas('comments', ['id' => $comment, 'body' => 'Revisar', 'deleted_at' => null]);
    }

    #[DataProvider('kinds')]
    public function test_comments_are_marked_as_read_for_whoever_reads_them(string $kind): void
    {
        ['owner' => $owner, 'reviewer' => $reviewer, 'url' => $url, 'block' => $block, 'comment' => $comment] = $this->commented($kind);
        $isRead = fn (string $user): array => $this->actingAsUser($user)->getJson($url)->assertOk()->json('data.*.is_read_by_me');

        $this->assertSame([false], $isRead($owner));
        $this->postJson("/api/v1/comments/{$comment}/read")->assertOk();
        $this->assertSame([true], $isRead($owner));

        $this->actingAsUser($reviewer)->postJson($url, ['body' => 'Otro', 'blockable_id' => $block])->assertCreated();
        $this->assertContains(false, $isRead($owner));
        $this->postJson("{$url}/mark-block-read", ['blockable_id' => $block])->assertOk();
        $this->assertSame([true, true], $isRead($owner));
    }

    /** Separarlos por versión ocultaría los que ya hay guardados en las revisiones en curso. */
    public function test_the_comments_of_a_document_stay_from_one_version_to_the_next(): void
    {
        ['owner' => $owner, 'reviewer' => $reviewer, 'url' => $url] = $this->commented('documents');
        $document = explode('/', $url)[4];

        foreach (['Versión 1', 'Versión 2'] as $version) {
            $review = (string) DB::table('document_reviews')->where('document_id', $document)->value('id');
            $this->actingAsUser($reviewer)->postJson("/api/v1/documents/{$document}/reviews/{$review}/approve")->assertOk();
            $this->actingAsUser($owner)->postJson("/api/v1/documents/{$document}/new-version")->assertOk();
            $this->submitDocument($document, $owner);
            $this->postJson($url, ['body' => 'Después de la '.$version])->assertCreated();
        }

        $this->getJson($url)->assertOk()->assertJsonCount(3, 'data');
    }

    #[DataProvider('kinds')]
    public function test_the_text_of_a_deleted_comment_is_not_sent(string $kind): void
    {
        ['owner' => $owner, 'reviewer' => $reviewer, 'url' => $url, 'block' => $block, 'comment' => $comment] = $this->commented($kind);
        $this->actingAsUser($reviewer)->deleteJson("/api/v1/comments/{$comment}")->assertNoContent();

        foreach ([$owner, $reviewer] as $reader) {
            $this->actingAsUser($reader);
            foreach ([$this->getJson($url), $this->postJson("{$url}/mark-block-read", ['blockable_id' => $block])] as $response) {
                $response->assertOk()->assertJsonPath('data.0.id', $comment)->assertJsonPath('data.0.is_deleted', true)
                    ->assertJsonPath('data.0.body', '')->assertDontSee('Revisar');
            }
        }
    }

    public function test_whoever_hands_over_a_document_leaves_its_comments(): void
    {
        [$owner, $reviewer] = [$this->member(), $this->member()];
        ['owner' => $author, 'document' => $document, 'reviews' => $reviews] = $this->documentInReview([$reviewer]);
        $this->actingAsUser($reviewer)->postJson("/api/v1/documents/{$document}/reviews/{$reviews[$reviewer]}/approve")->assertOk();
        $this->actingAsUser($author)->postJson("/api/v1/documents/{$document}/new-version")->assertSuccessful();
        $url = "/api/v1/documents/{$document}/comments";
        $mine = (string) $this->postJson($url, ['body' => 'Del autor'])->assertCreated()->json('data.id');
        $this->postJson("/api/v1/documents/{$document}/delegate", ['new_owner_id' => $owner])->assertSuccessful();
        $comment = (string) $this->actingAsUser($owner)->postJson($url, ['body' => 'Del titular'])->assertCreated()->json('data.id');
        $this->getJson($url)->assertOk()->assertJsonCount(2, 'data');

        $this->actingAsUser($author)->getJson($url)->assertOk()->assertJsonPath('data.*.id', [$mine]);
        $this->getJson("/api/v1/comments/{$comment}")->assertNotFound();
        $this->postJson("/api/v1/comments/{$comment}/read")->assertNotFound();
        $this->postJson($url, ['body' => 'Sigo aquí'])->assertForbidden();
        $this->deleteJson("/api/v1/comments/{$comment}")->assertNotFound();
    }
}
