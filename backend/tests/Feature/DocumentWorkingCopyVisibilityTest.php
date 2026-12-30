<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Document;
use App\Models\DocumentReview;
use App\Models\DocumentShare;
use App\Models\Template;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\SeedsWorkingRevisions;
use Tests\TestCase;

/**
 * Quién recibe la copia de trabajo de un documento y quién solo lo publicado, en todas
 * las salidas. La regla está en DocumentPolicy::viewWorkingCopy().
 */
final class DocumentWorkingCopyVisibilityTest extends TestCase
{
    use RefreshDatabase;
    use SeedsWorkingRevisions;

    private const READER = ['document.index', 'document.show', 'document.create', 'block.index', 'document.history.view'];

    /** Salidas con contenido: todas llevan el texto de la copia que se sirve. */
    private const CONTENT_OUTPUTS = ['', '/blocks', '/preview', '/pdf', '/export.docx', '/migration-payload'];

    /**
     * Documento con todo lo que puede delatar la copia de trabajo: texto, título, envíos a
     * revisión, motivo de rechazo y anclas de comentarios.
     */
    private function seedRevision(string $owner, string $status, bool $published = true): string
    {
        $doc = $this->seedDocument($owner, $status, $published);
        $id = $doc['document'];
        Document::query()->withoutGlobalScopes()->findOrFail($id)->headVersion->update([
            'changelog' => 'Envío '.self::DRAFT,
            'change_set' => [['cycle' => 1, 'blocks' => [['content' => $this->tiptap(self::DRAFT)]]]],
        ]);
        DocumentReview::query()->forceCreate([
            'id' => (string) Str::uuid(), 'document_id' => $id, 'reviewer_id' => (string) Str::uuid(), 'stage' => 1,
            'status' => 'rejected', 'rejection_reason' => 'Motivo '.self::DRAFT,
        ]);
        // Versión 2 de la plantilla: sin ella no hay nada que migrar.
        $this->seedPublishedVersion(Template::class, $doc['template']['template'], $owner, [
            'template' => ['name' => 'Plantilla publicada', 'status' => 'published', 'visibility_level' => 'global', 'created_by' => $owner],
            'blocks' => [['id' => $doc['template']['block'], 'block_type' => 'content', 'title' => 'Bloque', 'block_state' => 'editable', 'sort_order' => 1, 'default_content' => $this->tiptap('defecto v2')]],
        ], 2);

        return $id;
    }

    /** @return array<string, array{string}> */
    public static function workingStatuses(): array
    {
        return ['borrador' => ['draft'], 'en revisión' => ['in_review'], 'rechazado' => ['rejected']];
    }

    #[DataProvider('workingStatuses')]
    public function test_a_reader_gets_only_what_is_published(string $status): void
    {
        $id = $this->seedRevision($this->seedUser(), $status);
        $reader = $this->seedUser(self::READER);

        foreach (self::CONTENT_OUTPUTS as $output) {
            $body = $this->bodyFor($reader, "documents/{$id}{$output}");
            $this->assertStringContainsString(self::PUBLISHED, $body, $output);
            $this->assertStringNotContainsString(self::DRAFT, $body, $output);
        }

        $list = $this->bodyFor($reader, 'documents');
        $this->assertStringContainsString('Título publicado', $list);
        $this->assertStringNotContainsString(self::DRAFT, $list);

        $this->assertSame('{"data":[]}', $this->bodyFor($reader, "documents/{$id}/reviews"));
    }

    #[DataProvider('workingStatuses')]
    public function test_who_works_on_the_document_gets_the_working_copy(string $status): void
    {
        $owner = $this->seedUser(self::READER);
        $id = $this->seedRevision($owner, $status);
        $viewers = ['titular' => $owner, 'admin de lectura' => $this->seedUser(['dms.admin.read'])];
        foreach (['read', 'edit'] as $permission) {
            $viewers['compartido '.$permission] = $this->seedUser(self::READER);
            $this->share($id, $viewers['compartido '.$permission], $permission, $owner);
        }

        foreach ($viewers as $name => $viewer) {
            foreach ([...self::CONTENT_OUTPUTS, '/reviews'] as $output) {
                $this->assertStringContainsString(self::DRAFT, $this->bodyFor($viewer, "documents/{$id}{$output}"), $name.' '.$output);
            }
            $this->assertStringContainsString('Título '.self::DRAFT, $this->bodyFor($viewer, 'documents'), $name);
        }
    }

    public function test_a_reviewer_gets_the_working_copy_only_while_it_is_in_review(): void
    {
        $reviewer = $this->seedUser(self::READER);
        foreach (['in_review' => self::DRAFT, 'rejected' => self::PUBLISHED, 'draft' => self::PUBLISHED] as $status => $expected) {
            $id = $this->seedRevision($this->seedUser(), $status);
            DocumentReview::query()->forceCreate([
                'id' => (string) Str::uuid(), 'document_id' => $id, 'reviewer_id' => $reviewer, 'stage' => 1, 'status' => 'pending',
            ]);

            foreach (self::CONTENT_OUTPUTS as $output) {
                $this->assertStringContainsString($expected, $this->bodyFor($reviewer, "documents/{$id}{$output}"), $status.$output);
            }
        }
    }

    public function test_a_former_owner_gets_only_what_is_published(): void
    {
        $author = $this->seedUser(self::READER);
        $id = $this->seedRevision($author, 'draft');
        $head = Document::query()->withoutGlobalScopes()->findOrFail($id)->headVersion;
        $head->update(['snapshot_data' => array_replace_recursive($head->snapshot_data, ['document' => ['owner_id' => $this->seedUser()]])]);

        foreach (self::CONTENT_OUTPUTS as $output) {
            $this->assertStringNotContainsString(self::DRAFT, $this->bodyFor($author, "documents/{$id}{$output}"), $output);
        }
    }

    /** docs/src/backlog/F-05.1: un colaborador puede abrir el borrador que se le comparte. */
    public function test_a_shared_draft_never_published_can_be_opened(): void
    {
        $owner = $this->seedUser();
        $id = $this->seedRevision($owner, 'draft', published: false);
        $shared = $this->seedUser(self::READER);
        $this->share($id, $shared, 'edit', $owner);

        $this->assertStringContainsString(self::DRAFT, $this->bodyFor($shared, 'documents/'.$id));
        $this->actingAsUser($this->seedUser(self::READER))->getJson('/api/v1/documents/'.$id)->assertNotFound();
    }

    public function test_comment_anchors_of_the_working_copy_are_not_shown_to_readers(): void
    {
        $owner = $this->seedUser(['document.show']);
        $id = $this->seedRevision($owner, 'draft');
        $commentId = (string) Str::uuid();
        DB::table('comments')->insert([
            'id' => $commentId, 'commentable_type' => Document::class, 'commentable_id' => $id, 'author_id' => $owner,
            'body' => 'Comentario', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->actingAsUser($owner)->postJson("/api/v1/document/{$id}/anchored-comments", [
            'comment_id' => $commentId, 'anchor_from' => 1, 'anchor_to' => 5, 'anchor_text_snapshot' => self::DRAFT,
        ])->assertCreated();

        $this->assertStringContainsString(self::DRAFT, $this->bodyFor($owner, "document/{$id}/anchored-comments"));
        $this->assertSame('{"data":[]}', $this->bodyFor($this->seedUser(self::READER), "document/{$id}/anchored-comments"));
    }

    private function share(string $documentId, string $userId, string $permission, string $owner): void
    {
        DocumentShare::query()->forceCreate([
            'id' => (string) Str::uuid(), 'document_id' => $documentId, 'user_id' => $userId, 'permission' => $permission, 'granted_by' => $owner,
        ]);
    }
}
