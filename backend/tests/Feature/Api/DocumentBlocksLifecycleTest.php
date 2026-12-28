<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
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
        $this->submitDocument($document, $owner);
        $this->postJson("/api/v1/documents/{$document}/new-version")->assertOk();
        $this->deleteJson("/api/v1/documents/{$document}/blocks/{$this->block($document, 'Anexo')['document_block_id']}")->assertNoContent();

        $this->deleteJson("/api/v1/documents/{$document}/versions/{$this->headVersionId($document)}")->assertOk();

        $this->assertHeadStatus('published', $document);
        $this->assertStringContainsString('Escrito 1', json_encode($this->block($document, 'Anexo')['content']));
    }
}
