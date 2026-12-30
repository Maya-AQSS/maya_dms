<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Document;
use App\Models\DocumentBlock;
use App\Models\EntityVersion;
use App\Models\Template;
use App\Models\TemplateBlock;
use App\Models\Theme;
use App\Services\Contracts\DocumentRenderServiceInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Tests\Concerns\SeedsWorkingRevisions;
use Tests\TestCase;

/**
 * Una versión publicada se reconstruye sin depender del estado actual del documento ni
 * de la plantilla (docs/src/desarrollo/04_versionado_y_clonacion.md, §3 y §5).
 */
final class DocumentRenderForVersionTest extends TestCase
{
    use RefreshDatabase;
    use SeedsWorkingRevisions;

    private function renderer(): DocumentRenderServiceInterface
    {
        return app(DocumentRenderServiceInterface::class);
    }

    private function renderVersion(string $documentId, string $versionId): string
    {
        return $this->renderer()->renderHtmlForVersion($documentId, EntityVersion::query()->findOrFail($versionId)->snapshot_data);
    }

    public function test_version_uses_only_the_title_and_blocks_of_its_snapshot(): void
    {
        $owner = $this->seedUser();
        $doc = $this->seedDocument($owner, 'draft');

        // Bloque que entró en el documento después de publicar.
        $newer = (string) Str::uuid();
        TemplateBlock::query()->forceCreate([
            'id' => $newer, 'template_id' => $doc['template']['template'], 'block_type' => 'content', 'title' => 'Nuevo',
            'default_content' => $this->tiptap('DEFECTO-NUEVO'), 'block_state' => 'editable', 'sort_order' => 2,
        ]);
        DocumentBlock::query()->forceCreate([
            'id' => (string) Str::uuid(), 'document_id' => $doc['document'], 'template_block_id' => $newer,
            'content' => $this->tiptap('CONTENIDO-NUEVO')['content'], 'is_filled' => true, 'sort_order' => 2,
        ]);

        $html = $this->renderVersion($doc['document'], $doc['version']);

        $this->assertStringContainsString(self::PUBLISHED, $html);
        $this->assertStringContainsString('<title>Título publicado</title>', $html);
        $this->assertStringNotContainsString(self::DRAFT, $html);
        $this->assertStringNotContainsString('CONTENIDO-NUEVO', $html);
        $this->assertStringNotContainsString('DEFECTO-NUEVO', $html);
    }

    public function test_a_snapshot_without_title_does_not_take_the_current_one(): void
    {
        $doc = $this->seedDocument($this->seedUser(), 'draft');

        $this->assertStringNotContainsString(self::DRAFT, $this->renderer()->renderHtmlForVersion($doc['document'], ['blocks' => []]));
    }

    public function test_version_keeps_a_block_deleted_afterwards(): void
    {
        $doc = $this->seedDocument($this->seedUser(), 'draft');
        DocumentBlock::query()->findOrFail($doc['block'])->delete();
        TemplateBlock::query()->findOrFail($doc['template']['block'])->delete();

        $this->assertStringContainsString(self::PUBLISHED, $this->renderVersion($doc['document'], $doc['version']));
    }

    public function test_a_template_draft_does_not_change_existing_documents(): void
    {
        $cover = fn (string $text): array => ['kind' => 'cover', 'regions' => [
            ['id' => 't', 'type' => 'text', 'box' => ['x' => 0, 'y' => 0, 'w' => 50, 'h' => 10], 'props' => ['text' => $text]],
        ]];
        $doc = $this->seedDocument($this->seedUser(), 'published', templateBlock: [
            'block_type' => 'cover', 'default_content' => $cover('PORTADA-V1'),
        ]);
        $block = TemplateBlock::query()->findOrFail($doc['template']['block']);
        $block->forceFill(['block_type' => 'cover', 'default_content' => $cover('PORTADA-V2')])->save();

        $html = $this->renderer()->renderHtml($doc['document']);
        $this->assertStringContainsString('PORTADA-V1', $html);
        $this->assertStringNotContainsString('PORTADA-V2', $html);

        $block->delete();
        $this->assertStringContainsString('PORTADA-V1', $this->renderer()->renderHtml($doc['document']));
        $this->assertStringContainsString('PORTADA-V1', $this->renderVersion($doc['document'], $doc['version']));
    }

    public function test_the_theme_is_the_one_the_template_was_published_with(): void
    {
        $owner = $this->seedUser(['template.create']);
        $theme = fn (string $color): string => (string) Theme::query()->forceCreate([
            'id' => (string) Str::uuid(), 'name' => 'Tema', 'status' => 'published', 'created_by' => $owner,
            'palette' => ['primary' => $color], 'typography' => [], 'layout' => [], 'accessibility' => [],
        ])->id;
        $doc = $this->seedDocument($owner, 'published');
        $template = Template::query()->withoutGlobalScopes()->findOrFail($doc['template']['template']);
        $template->forceFill(['theme_id' => $theme('#111111')])->save();
        $this->assertStringContainsString('--color-primary: #111111', $this->renderer()->renderHtml($doc['document']));

        // Se publica la versión 2 con ese tema, el documento pasa a usarla y después cambia el borrador.
        $template->headVersion->update(['status' => 'draft', 'snapshot_data' => array_replace_recursive(
            $template->headVersion->snapshot_data,
            ['template' => ['status' => 'draft', 'visibility_level' => 'personal']],
        )]);
        $this->actingAsUser($owner)->postJson("/api/v1/templates/{$template->id}/publish", ['changelog' => 'v2'])->assertOk();
        $v2 = EntityVersion::query()->where('versionable_id', $template->id)->where('version_number', 2)->value('id');
        Document::query()->withoutGlobalScopes()->findOrFail($doc['document'])->forceFill(['template_version_id' => $v2])->save();
        Template::query()->withoutGlobalScopes()->findOrFail($template->id)->forceFill(['theme_id' => $theme('#222222')])->save();

        $this->assertStringContainsString('--color-primary: #111111', $this->renderer()->renderHtml($doc['document']));
    }

    public function test_downloads_the_pdf_of_a_published_version(): void
    {
        Process::fake(['*' => Process::result(output: '%PDF-1.7')]);
        $owner = $this->seedUser();
        $doc = $this->seedDocument($owner, 'draft');

        $response = $this->actingAsUser($owner)->get("/api/v1/documents/{$doc['document']}/versions/{$doc['version']}/pdf");

        $response->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertSame('attachment; filename="T__tulo_publicado_v1.pdf"', $response->headers->get('Content-Disposition'));
        Process::assertRan(function ($process): bool {
            $html = (string) stream_get_contents($process->input, offset: 0);

            return str_contains($html, self::PUBLISHED) && ! str_contains($html, self::DRAFT);
        });
    }

    public function test_the_working_copy_is_not_a_version(): void
    {
        $owner = $this->seedUser();
        foreach (['draft', 'published'] as $status) {
            $doc = $this->seedDocument($owner, $status);
            $head = Document::query()->withoutGlobalScopes()->findOrFail($doc['document'])->head_entity_version_id;

            $this->actingAsUser($owner)->getJson("/api/v1/documents/{$doc['document']}/versions/{$doc['version']}")->assertOk();
            $this->actingAsUser($owner)->getJson("/api/v1/documents/{$doc['document']}/versions/{$head}")->assertNotFound();
        }
    }
}
