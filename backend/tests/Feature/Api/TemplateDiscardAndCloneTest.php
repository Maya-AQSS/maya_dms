<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Theme;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\SeedsReviewWorkflow;
use Tests\TestCase;

/**
 * Descartar un borrador deja la plantilla como se publicó, y clonarla la copia entera.
 */
final class TemplateDiscardAndCloneTest extends TestCase
{
    use RefreshDatabase;
    use SeedsReviewWorkflow;

    private function theme(string $owner): string
    {
        $id = (string) Str::uuid();
        Theme::query()->forceCreate(['id' => $id, 'name' => 'Tema', 'status' => 'published', 'created_by' => $owner]);

        return $id;
    }

    /** @return list<array<string, mixed>> */
    private function liveBlocks(string $template): array
    {
        return DB::table('template_blocks')->where('template_id', $template)->whereNull('deleted_at')->orderBy('sort_order')
            ->get(['id', 'title', 'default_content', 'block_state', 'sort_order', 'block_type', 'page_break_after', 'theme_id', 'apply_theme'])
            ->map(fn (object $row): array => (array) $row)->all();
    }

    /** @return array<string, array{bool}> */
    public static function discardRoutes(): array
    {
        return ['descartar la versión' => [true], 'borrar la plantilla' => [false]];
    }

    #[DataProvider('discardRoutes')]
    public function test_discarding_a_draft_restores_what_was_published(bool $byVersion): void
    {
        $owner = $this->member();
        [$theme, $otherTheme] = [$this->theme($owner), $this->theme($owner)];
        $template = $this->publishedTemplate($owner, ['theme_id' => $theme], blocks: [
            ['theme_id' => $theme, 'apply_theme' => false], ['block_type' => 'cover', 'page_break_after' => true], [],
        ]);
        $published = $this->liveBlocks($template);
        $url = "/api/v1/templates/{$template}";
        $this->actingAsUser($owner)->postJson("{$url}/new-version")->assertOk();
        $this->patchJson($url, ['theme_id' => $otherTheme, 'name' => 'Otro nombre'])->assertOk();
        $this->putJson("/api/v1/blocks/{$published[0]['id']}", [
            'title' => 'Cambiado', 'block_type' => 'cover', 'page_break_after' => true, 'theme_id' => $otherTheme, 'apply_theme' => true,
        ])->assertOk();
        $this->deleteJson("/api/v1/blocks/{$published[1]['id']}")->assertNoContent();
        $this->postJson("{$url}/blocks", ['title' => 'Añadido'])->assertCreated();

        $this->deleteJson($byVersion ? "{$url}/versions/{$this->headVersionId($template)}" : $url)->assertOk();

        $this->assertHeadStatus('published', $template);
        $this->assertSame($published, $this->liveBlocks($template));
        $this->assertDatabaseHas('templates', ['id' => $template, 'theme_id' => $theme]);
        $this->assertSame('Plantilla', $this->headSnapshot($template)['template']['name']);
    }

    /** @return array<string, array{bool}> */
    public static function cloneSources(): array
    {
        return ['desde la versión publicada' => [true], 'desde la plantilla viva' => [false]];
    }

    #[DataProvider('cloneSources')]
    public function test_a_clone_keeps_the_theme_and_the_blocks(bool $published): void
    {
        $owner = $this->member();
        $theme = $this->theme($owner);
        $template = $this->publishedTemplate($owner, ['theme_id' => $theme], blocks: [['theme_id' => $theme, 'page_break_after' => true], []]);
        if (! $published) {
            // Versiones antiguas, sin los bloques en el JSON: se clona de lo vivo.
            DB::statement('ALTER TABLE entity_versions DISABLE TRIGGER entity_versions_append_only_snapshots');
            DB::table('entity_versions')->where('id', $this->latestVersionId($template))->update(['snapshot_data' => json_encode(['template' => ['name' => 'x']])]);
        }

        $clone = (string) $this->actingAsUser($owner)->postJson("/api/v1/templates/{$template}/clone")->assertCreated()->json('data.id');

        $this->assertDatabaseHas('templates', ['id' => $clone, 'theme_id' => $theme]);
        $withoutId = fn (array $block): array => array_diff_key($block, ['id' => true]);
        $this->assertSame(array_map($withoutId, $this->liveBlocks($template)), array_map($withoutId, $this->liveBlocks($clone)));
    }
}
