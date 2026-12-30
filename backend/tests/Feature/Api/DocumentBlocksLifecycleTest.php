<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Document;
use App\Models\DocumentBlock;
use App\Models\Template;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\SeedsReviewWorkflow;
use Tests\TestCase;

/**
 * Los bloques de un documento cuando cambia la versión de su plantilla o se descarta un borrador.
 */
final class DocumentBlocksLifecycleTest extends TestCase
{
    use RefreshDatabase;
    use SeedsReviewWorkflow;

    /** @return array<string, mixed> */
    private function block(string $document, string $title): array
    {
        return collect($this->getJson("/api/v1/documents/{$document}/blocks")->assertOk()->json('data'))->firstWhere('title', $title) ?? [];
    }

    /**
     * Publica una versión nueva de la plantilla con los cambios y pasa el documento a ella.
     *
     * @param  array<string, string>  $removed  Qué se hace en el documento con los bloques que ya no están.
     */
    private function moveToNewTemplateVersion(string $template, string $document, string $owner, callable $changes, array $removed = []): TestResponse
    {
        $this->actingAsUser($owner)->postJson("/api/v1/templates/{$template}/new-version")->assertOk();
        $changes();
        $this->publishTemplate($template, $owner);

        return $this->postJson("/api/v1/documents/{$document}/apply-template-migration", [
            'target_template_version_id' => $this->latestVersionId($template), 'migrated_blocks' => [], 'removed_block_actions' => $removed,
        ])->assertOk();
    }

    public function test_a_locked_block_takes_the_text_of_the_new_template_version(): void
    {
        $owner = $this->member();
        $template = $this->publishedTemplate($owner, blocks: [
            [], ['title' => 'Legal', 'block_state' => 'locked', 'default_content' => $this->paragraph('Texto legal 1')],
        ]);
        $document = $this->draftDocument($template, $owner);
        $legal = (string) DB::table('template_blocks')->where('template_id', $template)->where('title', 'Legal')->value('id');

        $this->moveToNewTemplateVersion($template, $document, $owner, fn () => $this
            ->putJson("/api/v1/blocks/{$legal}", ['default_content' => $this->paragraph('Texto legal 2'), 'sort_order' => 0])->assertOk());

        $this->assertStringContainsString('Texto legal 2', json_encode($this->block($document, 'Legal')['content']));
        $this->assertStringContainsString('Escrito 0', json_encode($this->block($document, 'Bloque 0')['content']));
        $this->assertStringNotContainsString('Texto legal 1', $this->bodyFor($owner, "documents/{$document}/preview"));
        $this->assertDatabaseHas('document_blocks', ['document_id' => $document, 'template_block_id' => $legal, 'sort_order' => 0]);
    }

    public function test_a_block_dropped_by_the_template_keeps_its_rules_in_the_document(): void
    {
        $owner = $this->member();
        $template = $this->publishedTemplate($owner, blocks: [
            [], ['title' => 'Legal', 'block_state' => 'locked'], ['title' => 'Anexo', 'block_state' => 'optional'],
        ]);
        $document = $this->draftDocument($template, $owner);
        $dropped = DB::table('template_blocks')->where('template_id', $template)->where('sort_order', '>', 0)->pluck('id', 'title')->all();

        $this->moveToNewTemplateVersion($template, $document, $owner, function () use ($dropped): void {
            $this->putJson("/api/v1/blocks/{$dropped['Legal']}", ['title' => 'Cambio sin publicar'])->assertOk();
            array_map(fn (string $id) => $this->deleteJson("/api/v1/blocks/{$id}")->assertNoContent(), $dropped);
        }, array_fill_keys($dropped, 'keep'));

        $legal = $this->block($document, 'Legal');
        $this->assertSame([true, 'locked'], [$legal['is_orphaned'], $legal['block_state']]);
        $this->putJson("/api/v1/documents/{$document}/blocks/{$legal['document_block_id']}", ['content' => $this->paragraph('Otro')])->assertForbidden();
        $this->deleteJson("/api/v1/documents/{$document}/blocks/{$legal['document_block_id']}")->assertForbidden();

        $annex = $this->block($document, 'Anexo');
        $this->assertSame('optional', $annex['block_state']);
        $this->putJson("/api/v1/documents/{$document}/blocks/{$annex['document_block_id']}", ['content' => $this->paragraph('Otro')])->assertOk();
        $this->deleteJson("/api/v1/documents/{$document}/blocks/{$annex['document_block_id']}")->assertNoContent();
    }

    public function test_discarding_a_draft_brings_back_the_blocks_it_removed(): void
    {
        $owner = $this->member();
        $template = $this->publishedTemplate($owner, blocks: [[], ['title' => 'Anexo', 'block_state' => 'optional']]);
        $document = $this->draftDocument($template, $owner);
        $this->publishDocument($document, $owner);
        $this->postJson("/api/v1/documents/{$document}/new-version")->assertOk();
        $this->deleteJson("/api/v1/documents/{$document}/blocks/{$this->block($document, 'Anexo')['document_block_id']}")->assertNoContent();

        $this->deleteJson("/api/v1/documents/{$document}/versions/{$this->headVersionId($document)}")->assertOk();

        $this->assertHeadStatus('published', $document);
        $this->assertStringContainsString('Escrito 1', json_encode($this->block($document, 'Anexo')['content']));
    }

    /** @return array<string, array{mixed}> */
    public static function unreadableBlocks(): array
    {
        return ['faltan' => [null], 'no es una lista' => ['x'], 'filas sin identificar' => [[['content' => []]]], 'filas ilegibles' => [['x']]];
    }

    #[DataProvider('unreadableBlocks')]
    public function test_a_damaged_published_version_does_not_replace_the_draft(mixed $blocks): void
    {
        $owner = $this->member();
        $template = $this->publishedTemplate($owner);
        $document = $this->draftDocument($template, $owner);
        $this->publishDocument($document, $owner);
        Log::spy();

        foreach (['documents' => $document, 'templates' => $template] as $kind => $id) {
            $this->postJson("/api/v1/{$kind}/{$id}/new-version")->assertOk();
            $snapshot = ['blocks' => $blocks] + json_decode((string) DB::table('entity_versions')->where('id', $this->latestVersionId($id))->value('snapshot_data'), true);
            $this->seedPublishedVersion($kind === 'documents' ? Document::class : Template::class, $id, $owner, $blocks === null ? array_diff_key($snapshot, ['blocks' => 1]) : $snapshot, 2);

            $this->deleteJson("/api/v1/{$kind}/{$id}/versions/{$this->headVersionId($id)}")->assertUnprocessable()->assertJsonValidationErrors('version');
            $this->deleteJson("/api/v1/{$kind}/{$id}")->assertUnprocessable();

            $this->assertHeadStatus('draft', $id);
        }
        $this->assertSame(1, DB::table('document_blocks')->where('document_id', $document)->whereNull('deleted_at')->count());
        $this->assertSame(1, DB::table('template_blocks')->where('template_id', $template)->whereNull('deleted_at')->count());
        Log::shouldHaveReceived('error')->withArgs(fn (string $message): bool => $message === 'version.published_snapshot_unreadable')->times(4);
    }

    public function test_a_block_shown_as_mandatory_cannot_be_sent_empty(): void
    {
        $owner = $this->member();
        $doc = $this->seedDocument($owner, 'draft', published: false, templateBlock: ['block_state' => null]);
        DocumentBlock::query()->whereKey($doc['block'])->update(['content' => null, 'is_filled' => false]);

        $this->actingAsUser($owner);
        $this->assertSame('editable', $this->block($doc['document'], 'Bloque')['block_state']);
        $this->postJson("/api/v1/documents/{$doc['document']}/submit", ['changelog' => 'x'])
            ->assertUnprocessable()->assertJsonValidationErrors(['missing_template_block_ids']);
    }
}
