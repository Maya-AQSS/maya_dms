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
 * Qué temas se pueden poner a una plantilla, cuándo se borran y qué cambia al editarlos.
 */
final class ThemeUsageRulesTest extends TestCase
{
    use RefreshDatabase;
    use SeedsReviewWorkflow;

    /** @param array<string, mixed> $attributes */
    private function theme(string $status = 'published', array $attributes = []): string
    {
        $id = (string) Str::uuid();
        Theme::query()->forceCreate($attributes + ['id' => $id, 'name' => 'Tema', 'status' => $status, 'created_by' => (string) Str::uuid()]);

        return $id;
    }

    /** @return array<string, array{string, array<string, mixed>}> */
    public static function unusableThemes(): array
    {
        return [
            'en borrador' => ['draft', []],
            'archivado' => ['archived', []],
            'borrado' => ['published', ['deleted_at' => '2026-01-01 00:00:00']],
        ];
    }

    /** @param array<string, mixed> $attributes */
    #[DataProvider('unusableThemes')]
    public function test_only_published_themes_can_be_assigned(string $status, array $attributes): void
    {
        $owner = $this->member();
        $template = $this->draftTemplate($owner);
        $block = (string) DB::table('template_blocks')->where('template_id', $template)->value('id');
        $body = ['theme_id' => $this->theme($status, $attributes)];
        $new = ['name' => 'Nueva', 'process_id' => (string) DB::table('processes')->value('id'),
            'delivery_deadline' => now()->addMonth()->toDateString(), 'document_delivery_deadline' => now()->addMonths(2)->toDateString()];

        $this->actingAsUser($owner);
        $this->postJson('/api/v1/templates', $new + $body)->assertUnprocessable()->assertJsonValidationErrors('theme_id');
        $this->patchJson("/api/v1/templates/{$template}", $body)->assertUnprocessable()->assertJsonValidationErrors('theme_id');
        $this->postJson("/api/v1/templates/{$template}/blocks", $body)->assertUnprocessable()->assertJsonValidationErrors('theme_id');
        $this->putJson("/api/v1/blocks/{$block}", $body)->assertUnprocessable()->assertJsonValidationErrors('theme_id');

        $body = ['theme_id' => $this->theme()];
        $this->postJson('/api/v1/templates', $new + $body)->assertCreated();
        $this->patchJson("/api/v1/templates/{$template}", $body)->assertOk();
        $this->postJson("/api/v1/templates/{$template}/blocks", $body)->assertCreated();
        $this->putJson("/api/v1/blocks/{$block}", $body)->assertOk();
    }

    /** El asistente reenvía el tema que ya tenía: archivarlo no puede impedir guardar. */
    public function test_a_template_keeps_the_theme_it_already_had(): void
    {
        $owner = $this->member();
        $theme = $this->theme();
        $template = $this->draftTemplate($owner, ['theme_id' => $theme], blocks: [['theme_id' => $theme]]);
        $block = (string) DB::table('template_blocks')->where('template_id', $template)->value('id');
        DB::table('themes')->where('id', $theme)->update(['status' => 'archived']);

        $this->actingAsUser($owner)->patchJson("/api/v1/templates/{$template}", ['name' => 'Otra', 'theme_id' => $theme])->assertOk();
        $this->putJson("/api/v1/blocks/{$block}", ['title' => 'Otro', 'theme_id' => $theme])->assertOk();
    }

    public function test_a_theme_in_use_is_not_deleted(): void
    {
        $admin = $this->seedUser(['theme.show', 'theme.delete']);
        $owner = $this->member();
        $delete = fn (string $theme) => $this->actingAsUser($admin)->deleteJson("/api/v1/themes/{$theme}");

        [$ofTemplate, $ofBlock, $ofVersion, $free] = [$this->theme(), $this->theme(), $this->theme(), $this->theme()];
        $this->draftTemplate($owner, ['theme_id' => $ofTemplate], blocks: [['theme_id' => $ofBlock]]);
        $template = $this->publishedTemplate($owner, ['theme_id' => $ofVersion]);
        DB::table('templates')->where('id', $template)->update(['theme_id' => null]);

        $delete($ofTemplate)->assertConflict();
        $delete($ofBlock)->assertConflict();
        $delete($ofVersion)->assertConflict();
        $delete($free)->assertNoContent();
        $this->assertSoftDeleted('themes', ['id' => $free]);
    }

    public function test_editing_part_of_a_theme_keeps_the_rest(): void
    {
        $editor = $this->seedUser(['theme.show', 'theme.update']);
        $theme = $this->theme(attributes: [
            'description' => 'Con descripción',
            'palette' => ['primary' => '#111111', 'accent' => '#222222'],
            'typography' => ['body_font' => 'Arial', 'base_size_pt' => 11],
            'accessibility' => ['language' => 'es', 'author' => 'Autora'],
        ]);
        $url = "/api/v1/themes/{$theme}";

        $this->actingAsUser($editor)->patchJson($url, [
            'palette' => ['primary' => '#333333'], 'typography' => ['base_size_pt' => 12], 'accessibility' => ['title' => 'Título'],
        ])->assertOk()
            ->assertJsonPath('data.description', 'Con descripción')
            ->assertJsonPath('data.palette.primary', '#333333')
            ->assertJsonPath('data.palette.accent', '#222222')
            ->assertJsonPath('data.typography.body_font', 'Arial')
            ->assertJsonPath('data.typography.base_size_pt', 12)
            ->assertJsonPath('data.accessibility.language', 'es')
            ->assertJsonPath('data.accessibility.author', 'Autora');

        $this->patchJson($url, ['description' => null])->assertOk()->assertJsonPath('data.description', null);
    }
}
