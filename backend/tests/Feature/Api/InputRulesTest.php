<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\DTOs\Templates\UpdateTemplateDto;
use App\Models\Comment;
use App\Models\Document;
use App\Models\Process;
use App\Models\Template;
use App\Services\Contracts\TemplateServiceInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\SeedsReviewWorkflow;
use Tests\TestCase;

/**
 * Entradas que antes se aceptaban y dejaban datos incoherentes, o acababan en un 500.
 */
final class InputRulesTest extends TestCase
{
    use RefreshDatabase;
    use SeedsReviewWorkflow;

    /** @return array<string, array{string, string, string}> */
    public static function scopes(): array
    {
        return [
            'tipo de estudio' => ['study_type', 'study_type_id', 'user_study_types'],
            'estudio' => ['study', 'study_id', 'user_studies'],
            'módulo' => ['module', 'module_id', 'user_course_modules'],
        ];
    }

    /** Los datos académicos de una plantilla personal no se comprueban; al compartirla, sí. */
    #[DataProvider('scopes')]
    public function test_changing_the_visibility_checks_the_resulting_scope(string $level, string $field, string $membership): void
    {
        $owner = $this->member();
        $withScope = $this->draftTemplate($owner, ['visibility_level' => 'personal', $field => '7']);
        $withoutScope = $this->draftTemplate($owner, ['visibility_level' => 'personal']);
        $change = fn (string $template) => $this->actingAsUser($owner)->patchJson("/api/v1/templates/{$template}", ['visibility_level' => $level]);

        $change($withScope)->assertUnprocessable()->assertJsonValidationErrors($field);
        $change($withoutScope)->assertUnprocessable()->assertJsonValidationErrors($field);

        DB::table($membership)->insert(['id' => (string) Str::uuid(), 'user_id' => $owner, $field => '7']);
        Cache::flush();
        $change($withScope)->assertOk();
        // Con el ámbito ya puesto, editar otra cosa no lo vuelve a pedir.
        $this->patchJson("/api/v1/templates/{$withScope}", ['name' => 'Otro nombre'])->assertOk();
    }

    public function test_sharing_with_a_team_requires_being_in_it(): void
    {
        $owner = $this->member();
        $team = (string) Str::uuid();
        DB::table('teams')->insert(['id' => $team, 'name' => 'Equipo']);
        $template = $this->draftTemplate($owner, ['visibility_level' => 'personal', 'team_id' => $team]);

        $this->actingAsUser($owner)->patchJson("/api/v1/templates/{$template}", ['visibility_level' => 'team'])
            ->assertUnprocessable()->assertJsonValidationErrors('team_id');
    }

    /** @return array<string, array{string}> */
    public static function listings(): array
    {
        return [
            'documentos' => ['documents?favorite_ids=%s'], 'plantillas' => ['templates?favorite_ids=%s'], 'procesos' => ['processes?parent_id=%s'],
        ];
    }

    #[DataProvider('listings')]
    public function test_a_filter_with_a_malformed_id_is_a_validation_error(string $url): void
    {
        $this->actingAsUser($this->seedUser(['document.index', 'template.index', 'process.index']));

        $this->getJson('/api/v1/'.sprintf($url, 'abc'))->assertUnprocessable();
        $this->getJson('/api/v1/'.sprintf($url, Str::uuid()))->assertOk();
    }

    public function test_the_root_processes_can_still_be_listed(): void
    {
        $this->actingAsUser($this->seedUser(['process.index']))->getJson('/api/v1/processes?parent_id=root')->assertOk();
    }

    public function test_processes_do_not_form_cycles(): void
    {
        $this->actingAsUser($this->seedUser(['process.create', 'process.update', 'process.show', 'process.index']));
        $body = fn (string $code, ?string $parent, string $icon = 'folder'): array => [
            'code' => $code, 'name' => $code, 'alias' => $code, 'process_parent_id' => $parent, 'icon' => $icon,
        ];
        $create = fn (string $code, ?string $parent = null): string => (string) $this->postJson('/api/v1/processes', $body($code, $parent))->assertCreated()->json('data.id');
        $a = $create('A');
        $b = $create('B', $a);
        $c = $create('C', $b);
        $deleted = $create('D');
        Process::query()->findOrFail($deleted)->delete();

        foreach ([$a, $b, $c, $deleted] as $parent) {
            $this->patchJson("/api/v1/processes/{$a}", $body('A', $parent))->assertUnprocessable()->assertJsonValidationErrors('process_parent_id');
        }
        $this->postJson('/api/v1/processes', $body('E', $deleted))->assertUnprocessable()->assertJsonValidationErrors('process_parent_id');
        $this->postJson('/api/v1/processes', $body('E', null, str_repeat('i', 41)))->assertUnprocessable()->assertJsonValidationErrors('icon');
        $this->patchJson("/api/v1/processes/{$c}", $body('C', $a))->assertOk();
    }

    public function test_the_content_of_a_document_block_is_a_list_of_nodes(): void
    {
        $owner = $this->member();
        $document = $this->draftDocument($this->publishedTemplate($owner), $owner);
        $url = "/api/v1/documents/{$document}/blocks/".DB::table('document_blocks')->where('document_id', $document)->value('id');

        $this->actingAsUser($owner);
        foreach (['texto', 7, true] as $content) {
            $this->putJson($url, ['content' => $content])->assertUnprocessable()->assertJsonValidationErrors('content');
        }
        $this->putJson($url, ['content' => null])->assertOk();
    }

    public function test_a_comment_from_an_earlier_review_does_not_explain_a_rejection(): void
    {
        $reviewer = $this->member();
        ['document' => $document, 'reviews' => $reviews] = $this->documentInReview([$reviewer]);
        $url = "/api/v1/documents/{$document}/reviews/{$reviews[$reviewer]}/reject";
        $comment = fn (string $when) => Comment::query()->forceCreate([
            'id' => (string) Str::uuid(), 'commentable_type' => Document::class, 'commentable_id' => $document,
            'body' => 'Revisar', 'author_id' => $reviewer, 'created_at' => $when,
        ]);

        $comment(now()->subYear()->toDateTimeString());
        $this->actingAsUser($reviewer)->postJson($url)->assertUnprocessable()->assertJsonValidationErrors('rejection_reason');

        $comment(now()->toDateTimeString());
        $this->postJson($url)->assertOk();
    }

    public function test_the_deadlines_of_a_template_cannot_be_emptied(): void
    {
        $owner = $this->member();
        $template = $this->draftTemplate($owner);
        $this->actingAsUser($owner)->patchJson("/api/v1/templates/{$template}", ['delivery_deadline' => null])->assertUnprocessable();

        $this->expectException(ValidationException::class);
        $this->app->make(TemplateServiceInterface::class)->update(
            Template::query()->withoutGlobalScopes()->findOrFail($template),
            new UpdateTemplateDto(deliveryDeadline: null, setDeliveryDeadline: true),
        );
    }

    /** @return array<string, array{string}> */
    public static function documentChanges(): array
    {
        return ['los datos' => ['data'], 'un bloque' => ['block'], 'el estado' => ['status']];
    }

    /** Los datos y los bloques están en otras tablas, pero el listado ordena por la fecha del documento. */
    #[DataProvider('documentChanges')]
    public function test_a_change_counts_as_the_last_modification(string $change): void
    {
        $owner = $this->member();
        $template = $this->publishedTemplate($owner);
        [$changed, $other] = [$this->draftDocument($template, $owner), $this->draftDocument($template, $owner)];
        DB::table('documents')->where('id', $changed)->update(['updated_at' => now()->subDays(2)]);
        DB::table('documents')->where('id', $other)->update(['updated_at' => now()->subDay()]);
        $first = fn (string $listing): string => $this->actingAsUser($owner)->getJson("/api/v1/{$listing}?sort_by=updated_at&sort_dir=desc")->json('data.0.id');
        $this->assertSame($other, $first('documents'));

        $url = "/api/v1/documents/{$changed}";
        match ($change) {
            'data' => $this->patchJson($url, ['title' => 'Otro'])->assertOk(),
            'block' => $this->putJson("{$url}/blocks/".DB::table('document_blocks')->where('document_id', $changed)->value('id'), ['content' => $this->paragraph('Otro')])->assertOk(),
            'status' => $this->postJson("{$url}/submit", ['changelog' => 'Envío'])->assertOk(),
        };

        $this->assertSame($changed, $first('documents'));
    }

    public function test_changing_a_template_or_its_blocks_counts_as_the_last_modification(): void
    {
        $owner = $this->member();
        [$changed, $other] = [$this->draftTemplate($owner), $this->draftTemplate($owner)];
        $block = (string) DB::table('template_blocks')->where('template_id', $changed)->value('id');

        foreach (["templates/{$changed}" => ['name' => 'Otra'], "blocks/{$block}" => ['title' => 'Otro']] as $path => $body) {
            DB::table('templates')->where('id', $changed)->update(['updated_at' => now()->subDays(2)]);
            DB::table('templates')->where('id', $other)->update(['updated_at' => now()->subDay()]);

            $this->actingAsUser($owner)->putJson("/api/v1/{$path}", $body)->assertOk();

            $this->getJson('/api/v1/templates?sort_by=updated_at&sort_dir=desc')->assertJsonPath('data.0.id', $changed);
        }
    }

    /** @return array<string, array{string, bool, bool}> Dirección, si se guarda y si se conserva al cambiar de versión. */
    public static function frames(): array
    {
        return [
            'https' => ['https://www.youtube.com/embed/x', true, true],
            'http' => ['http://www.youtube.com/embed/x', false, true],
            'código' => ['javascript:alert(1)', false, false],
            'código con espacios' => [" java\nscript:alert(1)", false, false],
            'datos' => ['data:text/html,x', false, false],
        ];
    }

    #[DataProvider('frames')]
    public function test_a_block_only_loads_https_frames(string $src, bool $isSaved, bool $isKept): void
    {
        $owner = $this->member();
        $template = $this->publishedTemplate($owner);
        $document = $this->draftDocument($template, $owner);
        $documentBlock = DB::table('document_blocks')->where('document_id', $document)->value('id');
        $draft = $this->draftTemplate($owner);
        $content = [['type' => 'blockquote', 'content' => [['type' => 'iframe', 'attrs' => ['src' => $src]]]]];
        $this->actingAsUser($owner);

        foreach ([
            'content' => $this->putJson("/api/v1/documents/{$document}/blocks/{$documentBlock}", ['content' => $content]),
            'default_content' => $this->postJson("/api/v1/templates/{$draft}/blocks", ['title' => 'Vídeo', 'default_content' => ['type' => 'doc', 'content' => $content]]),
        ] as $field => $response) {
            $isSaved ? $response->assertSuccessful() : $response->assertUnprocessable()->assertJsonValidationErrors($field);
        }

        $block = (string) DB::table('template_blocks')->where('template_id', $template)->value('id');
        $created = $this->postJson('/api/v1/documents', [
            'process_id' => Process::query()->value('id'), 'title' => 'Documento', 'template_id' => $template, 'migrated_blocks' => [$block => $content],
        ]);
        $isKept ? $created->assertCreated() : $created->assertUnprocessable()->assertJsonValidationErrors("migrated_blocks.{$block}");
    }

    public function test_a_malformed_media_context_is_a_validation_error(): void
    {
        $this->actingAsUser($this->member());

        foreach (['no-es-un-uuid', ['x']] as $id) {
            foreach (['template', 'document', 'theme', 'block'] as $type) {
                $this->postJson('/api/v1/media', ['image' => UploadedFile::fake()->image('a.png'), 'context_type' => $type, 'context_id' => $id])
                    ->assertUnprocessable()->assertJsonValidationErrors('context_id');
            }
        }
    }
}
