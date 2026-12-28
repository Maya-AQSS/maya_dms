<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Comment;
use App\Models\Document;
use App\Models\Process;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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
}
