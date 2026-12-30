<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Template;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\SeedsReviewWorkflow;
use Tests\TestCase;

/**
 * Quién ve una plantilla y los documentos hechos con ella lo decide su última versión publicada:
 * cambiarlo en la copia de trabajo no da ni quita acceso a nadie hasta publicar.
 */
final class TemplateVisibilityOnPublishTest extends TestCase
{
    use RefreshDatabase;
    use SeedsReviewWorkflow;

    private string $owner;

    private string $reader;

    private string $document;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->member();
        $this->reader = $this->seedUser(['template.index', 'template.show', 'document.index', 'document.show']);
    }

    private function publishedTemplateWithDocument(string $visibility): string
    {
        // También la personal tiene quien la valide: sin eso no se puede abrir.
        $template = $this->draftTemplate($this->owner, ['visibility_level' => $visibility], [$this->owner], [$this->owner]);
        $this->publishTemplate($template, $this->owner);
        $this->document = $this->draftDocument($template, $this->owner);
        $this->publishDocument($this->document, $this->owner);

        return $template;
    }

    private function assertReaderSees(bool $expected, string $template): void
    {
        $this->actingAsUser($this->reader);
        $status = $expected ? 200 : 404;
        $this->getJson("/api/v1/documents/{$this->document}")->assertStatus($status);
        $this->assertContains($this->getJson("/api/v1/templates/{$template}")->status(), $expected ? [200] : [403, 404]);
        $this->assertSame($expected, in_array($this->document, $this->getJson('/api/v1/documents')->assertOk()->json('data.*.id'), true));
        $this->assertSame($expected, in_array($template, $this->getJson('/api/v1/templates')->assertOk()->json('data.*.id'), true));
    }

    /** @return array<string, array{bool, string, string}> */
    public static function changes(): array
    {
        return [
            'cerrar, publicada' => [false, 'global', 'personal'],
            'cerrar, versión nueva en borrador' => [true, 'global', 'personal'],
            'abrir, publicada' => [false, 'personal', 'global'],
            'abrir, versión nueva en borrador' => [true, 'personal', 'global'],
        ];
    }

    #[DataProvider('changes')]
    public function test_a_change_of_visibility_counts_when_it_is_published(bool $inDraft, string $before, string $after): void
    {
        $template = $this->publishedTemplateWithDocument($before);
        $this->assertReaderSees($before === 'global', $template);

        $startRevision = fn () => $this->actingAsUser($this->owner)->postJson("/api/v1/templates/{$template}/new-version")->assertSuccessful();
        if ($inDraft) {
            $startRevision();
        }
        $this->actingAsUser($this->owner)->patchJson("/api/v1/templates/{$template}", ['visibility_level' => $after])->assertOk();
        $this->assertReaderSees($before === 'global', $template);

        if (! $inDraft) {
            $startRevision();
        }
        $this->publishTemplate($template, $this->owner);
        $this->assertReaderSees($after === 'global', $template);
    }

    /** @return array<string, array{string, string, string}> */
    public static function scopes(): array
    {
        return [
            'tipo de estudio' => ['study_type', 'study_type_id', 'user_study_types'],
            'estudio' => ['study', 'study_id', 'user_studies'],
            'módulo' => ['module', 'module_id', 'user_course_modules'],
            'equipo' => ['team', 'team_id', 'team_members'],
        ];
    }

    #[DataProvider('scopes')]
    public function test_the_scope_is_also_the_published_one(string $level, string $field, string $memberships): void
    {
        [$published, $draft] = [(string) Str::uuid(), (string) Str::uuid()];
        $newcomer = $this->seedUser(['template.show']);
        foreach ([$this->reader => $published, $newcomer => $draft] as $userId => $scope) {
            DB::table($memberships)->insert(['id' => (string) Str::uuid(), 'user_id' => $userId, $field => $scope]);
        }
        $template = $this->publishedTemplate($this->owner, ['visibility_level' => $level, $field => $published]);
        Template::query()->withoutGlobalScopes()->findOrFail($template)->update(['status' => 'draft', $field => $draft]);

        $this->actingAsUser($this->reader)->getJson("/api/v1/templates/{$template}")->assertOk();
        $this->assertContains($this->actingAsUser($newcomer)->getJson("/api/v1/templates/{$template}")->status(), [403, 404]);
    }

    public function test_a_version_that_does_not_say_who_sees_it_is_not_shared(): void
    {
        $template = $this->publishedTemplateWithDocument('global');
        $this->seedPublishedVersion(Template::class, $template, $this->owner, ['template' => ['name' => 'Dañada'], 'blocks' => []], 2);

        $this->assertReaderSees(false, $template);
        $this->actingAsUser($this->owner)->getJson("/api/v1/documents/{$this->document}")->assertOk();
        $this->getJson("/api/v1/templates/{$template}")->assertOk();
    }
}
