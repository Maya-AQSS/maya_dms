<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Comment;
use App\Models\Document;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\SeedsReviewWorkflow;
use Tests\TestCase;

/**
 * Hasta dónde llega lo que se comparte, se cede o se crea en un módulo.
 */
final class SharingAndScopeRulesTest extends TestCase
{
    use RefreshDatabase;
    use SeedsReviewWorkflow;

    /** @return array<string, array{string, int, int}> */
    public static function sharePermissions(): array
    {
        return ['solo lectura' => ['read', 403, 403], 'edición' => ['edit', 200, 204]];
    }

    /** `document.update` y `document.delete` piden contexto académico: un compartido `read` no lo es. */
    #[DataProvider('sharePermissions')]
    public function test_a_read_share_does_not_give_write_access(string $permission, int $edit, int $delete): void
    {
        [$owner, $guest] = [$this->member(), $this->member()];
        $document = $this->draftDocument($this->publishedTemplate($owner, ['visibility_level' => 'personal']), $owner);
        $url = "/api/v1/documents/{$document}";
        $block = (string) DB::table('document_blocks')->where('document_id', $document)->value('id');
        $this->actingAsUser($owner)->postJson("{$url}/shares", ['user_id' => $guest, 'permission' => $permission])->assertCreated();

        $this->actingAsUser($guest)->getJson($url)->assertOk();
        $this->patchJson($url, ['title' => 'Del invitado'])->assertStatus($edit);
        $this->putJson("{$url}/blocks/{$block}", ['content' => $this->paragraph('Del invitado')])->assertStatus($edit);
        $this->deleteJson($url)->assertStatus($delete);
    }

    /** Quien ya llega al documento por su contexto académico no pierde nada porque se lo compartan. */
    public function test_a_read_share_does_not_take_away_the_academic_access(): void
    {
        [$owner, $coordinator] = [$this->member(), $this->member()];
        DB::table('user_studies')->insert(['id' => (string) Str::uuid(), 'user_id' => $coordinator, 'study_id' => '101']);
        $document = $this->draftDocument($this->publishedTemplate($owner), $owner);
        $this->seedPublishedVersion(Document::class, $document, $owner, ['document' => ['study_id' => '101']]);
        $this->actingAsUser($owner)->postJson("/api/v1/documents/{$document}/shares", ['user_id' => $coordinator, 'permission' => 'read'])->assertCreated();

        $this->actingAsUser($coordinator)->patchJson("/api/v1/documents/{$document}", ['title' => 'Coordinado'])->assertOk();
    }

    public function test_nothing_is_shared_or_handed_over_to_someone_who_does_not_exist(): void
    {
        $owner = $this->member();
        $template = $this->publishedTemplate($owner);
        $document = $this->draftDocument($template, $owner);
        $nobody = (string) Str::uuid();

        $this->actingAsUser($owner)->postJson("/api/v1/documents/{$document}/shares", ['user_id' => $nobody, 'permission' => 'read'])
            ->assertUnprocessable()->assertJsonValidationErrors('user_id');
        $this->postJson("/api/v1/documents/{$document}/delegate", ['new_owner_id' => $nobody])
            ->assertUnprocessable()->assertJsonValidationErrors('new_owner_id');
        $this->patchJson("/api/v1/templates/{$template}", ['created_by' => $nobody])
            ->assertUnprocessable()->assertJsonValidationErrors('created_by');
    }

    public function test_an_anchor_only_takes_comments_of_its_own_document(): void
    {
        $owner = $this->member();
        $template = $this->publishedTemplate($owner);
        [$document, $other] = [$this->draftDocument($template, $owner), $this->draftDocument($template, $owner)];
        $comment = fn (string $id): string => (string) tap((string) Str::uuid(), fn (string $commentId) => Comment::query()->forceCreate([
            'id' => $commentId, 'commentable_type' => Document::class, 'commentable_id' => $id, 'body' => 'Comentario', 'author_id' => $owner,
        ]));
        $anchor = fn (string $commentId) => $this->actingAsUser($owner)
            ->postJson("/api/v1/document/{$document}/anchored-comments", ['comment_id' => $commentId, 'anchor_from' => 0, 'anchor_to' => 5]);

        $anchor($comment($other))->assertUnprocessable()->assertJsonValidationErrors('comment_id');
        $anchor($comment($document))->assertCreated();
    }

    public function test_comments_are_always_paginated(): void
    {
        $owner = $this->member();
        $document = $this->draftDocument($this->publishedTemplate($owner), $owner);

        foreach (['-1' => 1, '0' => 1, '5000' => 200] as $asked => $served) {
            $this->actingAsUser($owner)->getJson("/api/v1/documents/{$document}/comments?per_page={$asked}")
                ->assertOk()->assertJsonPath('meta.per_page', $served);
        }
    }

    public function test_a_document_is_created_from_a_module_only_by_its_teachers(): void
    {
        $owner = $this->member();
        DB::table('study_types')->insertOrIgnore(['id' => '2', 'name' => 'FP']);
        DB::table('studies')->insertOrIgnore(['id' => '101', 'study_type_id' => '2', 'name' => 'DAW', 'active' => true]);
        DB::table('course_modules')->insertOrIgnore(['id' => '101_9', 'study_id' => '101', 'name' => 'Módulo']);
        $this->publishedTemplate($owner, ['visibility_level' => 'module', 'module_id' => '101_9', 'study_id' => '101', 'study_type_id' => '2']);
        $create = fn (string $user) => $this->actingAsUser($user)->postJson('/api/v1/documents/create-from-module', [
            'module_id' => '101_9', 'process_id' => (string) DB::table('processes')->value('id'),
        ]);

        $create($owner)->assertUnprocessable()
            ->assertJsonPath('errors.module_id.0', 'El módulo indicado no pertenece a tu contexto académico.');

        $teacher = $this->member();
        DB::table('user_course_modules')->insert(['id' => (string) Str::uuid(), 'user_id' => $teacher, 'module_id' => '101_9']);
        $create($teacher)->assertCreated()->assertJsonPath('data.module_id', '101_9');
    }

    /** Como al crearlo: el equipo se elige solo con una plantilla global y en lugar del contexto académico. */
    public function test_the_team_and_the_academic_context_of_a_document_can_be_changed(): void
    {
        $owner = $this->member();
        $team = (string) Str::uuid();
        DB::table('teams')->insert(['id' => $team, 'name' => 'Equipo']);
        DB::table('team_members')->insert(['id' => (string) Str::uuid(), 'team_id' => $team, 'user_id' => $owner]);
        DB::table('user_study_types')->insert(['id' => (string) Str::uuid(), 'user_id' => $owner, 'study_type_id' => '2']);
        $document = $this->draftDocument($this->publishedTemplate($owner), $owner);
        $edit = fn (string $id, array $body) => $this->actingAsUser($owner)->patchJson("/api/v1/documents/{$id}", $body);

        $edit($document, ['study_type_id' => '2'])->assertOk()->assertJsonPath('data.study_type_id', '2');
        $edit($document, ['team_id' => $team])->assertUnprocessable()->assertJsonValidationErrors('team_id');
        $edit($document, ['team_id' => $team, 'study_type_id' => null])->assertOk()
            ->assertJsonPath('data.team_id', $team)->assertJsonPath('data.study_type_id', null);
        $edit($document, ['title' => 'Otro'])->assertOk()->assertJsonPath('data.team_id', $team);
        $edit($document, ['team_id' => null])->assertOk()->assertJsonPath('data.team_id', null);

        $personal = $this->draftDocument($this->publishedTemplate($owner, ['visibility_level' => 'personal']), $owner);
        $edit($personal, ['team_id' => $team])->assertUnprocessable()->assertJsonValidationErrors('team_id');
    }

    /** Si la lista se corta, tiene que ser siempre por el mismo sitio y con un orden que se entienda. */
    public function test_the_reviewer_candidates_come_in_alphabetical_order(): void
    {
        $owner = $this->member();
        foreach (range(60, 1) as $number) {
            $id = (string) Str::uuid();
            DB::table('users')->insert(['id' => $id, 'name' => sprintf('Persona %02d', $number), 'email' => $id.'@test.local', 'is_active' => true]);
            DB::table('user_resolved_permissions')->insert([['user_id' => $id, 'permission_slug' => 'template.review'], ['user_id' => $id, 'permission_slug' => 'document.review']]);
        }
        $expected = array_map(fn (int $number): string => sprintf('Persona %02d', $number), range(1, 50));

        $this->actingAsUser($owner);
        foreach (['reviewer-candidates', 'document-reviewer-candidates'] as $path) {
            $this->assertSame($expected, $this->getJson("/api/v1/users/{$path}?per_page=50")->assertOk()->json('data.*.name'));
        }
    }
}
