<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\TemplateVisibilityLevel;
use App\Models\Process;
use App\Models\Template;
use App\Models\TemplateDocumentReviewer;
use App\Models\TemplateReviewer;
use App\Services\Contracts\TemplateServiceInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Maya\Messaging\Publishers\NotificationPublisher;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\SeedsReviewWorkflow;
use Tests\TestCase;

/**
 * Qué hace falta para que una plantilla quede publicada, se llegue por `/publish`, por el
 * envío a validación o por la última aprobación.
 */
final class TemplatePublishingRulesTest extends TestCase
{
    use RefreshDatabase;
    use SeedsReviewWorkflow;

    /** @return array<string, array{string}> */
    public static function reviewModes(): array
    {
        return ['en paralelo' => ['parallel'], 'por etapas' => ['sequential']];
    }

    #[DataProvider('reviewModes')]
    public function test_a_reviewer_does_not_publish_without_the_rest(string $mode): void
    {
        [$owner, $first, $second] = [$this->member(), $this->member(), $this->member()];
        $template = $this->draftTemplate($owner, ['review_mode' => $mode], [$first, $second], [$this->member()]);
        $url = "/api/v1/templates/{$template}";
        $this->actingAsUser($owner)->postJson("{$url}/submit-review", ['changelog' => 'Envío'])->assertOk();

        $this->actingAsUser($first)->postJson("{$url}/publish", ['changelog' => 'Yo solo'])
            ->assertUnprocessable()->assertJsonValidationErrors('reviewers');
        $this->postJson("{$url}/approve-review")->assertOk();
        $this->postJson("{$url}/publish", ['changelog' => 'Yo solo'])->assertUnprocessable();

        $this->assertHeadStatus('in_review', $template);
        $this->assertDatabaseHas('template_reviewers', ['template_id' => $template, 'user_id' => $second, 'status' => 'pending']);
    }

    /** Los validadores conservan el «aprobado» del ciclo anterior hasta el siguiente envío. */
    public function test_the_approvals_of_the_previous_version_do_not_publish_the_next_one(): void
    {
        [$owner, $reviewer] = [$this->member(), $this->member()];
        $template = $this->draftTemplate($owner, [], [$reviewer], [$this->member()]);
        $url = "/api/v1/templates/{$template}";
        $this->actingAsUser($owner)->postJson("{$url}/submit-review", ['changelog' => 'Envío'])->assertOk();
        $this->actingAsUser($reviewer)->postJson("{$url}/approve-review")->assertOk();
        $this->actingAsUser($owner)->postJson("{$url}/new-version")->assertOk();

        $this->expectException(ValidationException::class);
        $this->app->make(TemplateServiceInterface::class)->publishWithSnapshot($template, 'Sin validar', $owner);
    }

    /** @return array<string, array{array<string, mixed>, bool}> */
    public static function blocks(): array
    {
        return [
            'modificable vacío' => [['block_state' => 'modifiable', 'default_content' => null], false],
            'bloqueado vacío' => [['block_state' => 'locked', 'default_content' => []], false],
            'editable vacío' => [['block_state' => 'editable', 'default_content' => null], true],
            'hoja en blanco' => [['block_state' => 'locked', 'block_type' => 'blank', 'default_content' => null], true],
        ];
    }

    /** @param array<string, mixed> $block */
    #[DataProvider('blocks')]
    public function test_submitting_and_publishing_ask_the_same_of_the_blocks(array $block, bool $accepted): void
    {
        $owner = $this->member();

        foreach (['publish', 'submit-review'] as $action) {
            $template = $this->draftTemplate($owner, ['visibility_level' => 'personal'], blocks: [[], $block]);

            $response = $this->actingAsUser($owner)->postJson("/api/v1/templates/{$template}/{$action}", ['changelog' => 'Publicación']);

            $accepted ? $response->assertOk() : $response->assertUnprocessable()->assertJsonValidationErrors('blocks');
        }
    }

    public function test_a_rejected_template_left_without_reviewers_can_be_published(): void
    {
        [$owner, $reviewer] = [$this->member(), $this->member()];
        $template = $this->draftTemplate($owner, ['visibility_level' => 'personal'], [$reviewer]);
        $url = "/api/v1/templates/{$template}";
        $this->actingAsUser($owner)->postJson("{$url}/submit-review", ['changelog' => 'Envío'])->assertOk();
        $this->actingAsUser($reviewer)->postJson("{$url}/reject-review")->assertOk();

        $this->actingAsUser($owner)->postJson("{$url}/reviewers", ['user_ids' => []])->assertOk();
        $this->postJson("{$url}/submit-review", ['changelog' => 'Sin validadores'])->assertOk();

        $this->assertHeadStatus('published', $template);
    }

    public function test_the_notice_to_document_owners_does_not_pass_a_user_off_as_a_document(): void
    {
        $sent = [];
        $this->mock(NotificationPublisher::class)->shouldReceive('send')
            ->andReturnUsing(function (string $type, string $recipientId, mixed ...$rest) use (&$sent): void {
                $sent[$type] = [$recipientId, end($rest)];
            });
        [$owner, $teacher] = [$this->member(), $this->member()];
        $template = $this->publishedTemplate($owner, documentReviewers: [$owner]);
        $document = $this->draftDocument($template, $teacher);
        $this->submitDocument($document, $teacher);
        $review = (string) DB::table('document_reviews')->where('document_id', $document)->value('id');
        // Rechazado: el titular aún tiene que corregirlo, así que también le afecta.
        $this->actingAsUser($owner)->postJson("/api/v1/documents/{$document}/reviews/{$review}/reject", ['rejection_reason' => 'Faltan datos'])->assertOk();

        $this->actingAsUser($owner)->postJson("/api/v1/templates/{$template}/new-version")->assertOk();
        $this->publishTemplate($template, $owner);

        $this->assertSame(
            [$teacher, ['template_id' => $template, 'template_name' => 'Plantilla', 'version' => 2]],
            $sent['template.version.affects_my_document'],
        );
    }

    /** Los bloques publicados son los validados: solo se cambian abriendo una versión nueva. */
    public function test_the_content_of_a_published_template_does_not_change(): void
    {
        [$owner, $editor] = [$this->member(), $this->member()];
        $template = $this->publishedTemplate($owner, blocks: [[], []]);
        $blocks = DB::table('template_blocks')->where('template_id', $template)->orderBy('sort_order')->pluck('id')->all();
        $change = fn (string $user): array => [
            $this->actingAsUser($user)->postJson("/api/v1/templates/{$template}/blocks", ['title' => 'Nuevo'])->status(),
            $this->putJson("/api/v1/blocks/{$blocks[0]}", ['default_content' => $this->paragraph('Sin validar')])->status(),
            $this->putJson('/api/v1/blocks/bulk', ['ids' => $blocks, 'block_state' => 'locked'])->status(),
            $this->patchJson("/api/v1/templates/{$template}/blocks/reorder", ['block_ids' => array_reverse($blocks)])->status(),
            $this->deleteJson("/api/v1/blocks/{$blocks[1]}")->status(),
        ];

        $this->assertSame([403, 403, 403, 403, 403], $change($owner));
        $this->assertSame([403, 403, 403, 403, 403], $change($editor));
        $this->actingAsUser($owner)->patchJson("/api/v1/templates/{$template}", ['name' => 'Otro nombre'])->assertOk();

        $this->postJson("/api/v1/templates/{$template}/new-version")->assertOk();
        $this->assertSame([201, 200, 200], array_slice($change($owner), 0, 3));
    }

    /** @return array<string, array{string}> */
    public static function sharedLevels(): array
    {
        $levels = array_diff(TemplateVisibilityLevel::values(), [TemplateVisibilityLevel::Personal->value]);

        return array_combine($levels, array_map(fn (string $level): array => [$level], $levels));
    }

    #[DataProvider('sharedLevels')]
    public function test_a_shared_template_is_not_published_without_reviewers(string $level): void
    {
        $owner = $this->member();
        foreach (['publish', 'submit-review'] as $action) {
            $template = $this->draftTemplate($owner, ['visibility_level' => $level]);

            $this->actingAsUser($owner)->postJson("/api/v1/templates/{$template}/{$action}", ['changelog' => 'Sin validadores'])
                ->assertUnprocessable()->assertJsonValidationErrors('reviewers');

            $this->assertHeadStatus('draft', $template);
        }
    }

    public function test_a_shared_template_also_needs_who_reviews_its_documents(): void
    {
        [$owner, $reviewer] = [$this->member(), $this->member()];
        $template = $this->draftTemplate($owner, [], [$reviewer]);
        $url = "/api/v1/templates/{$template}";
        $this->actingAsUser($owner)->postJson("{$url}/submit-review", ['changelog' => 'Envío'])
            ->assertUnprocessable()->assertJsonValidationErrors('document_reviewers');
        $this->postJson("{$url}/document-reviewers", ['user_ids' => [$reviewer]])->assertOk();
        $this->postJson("{$url}/submit-review", ['changelog' => 'Envío'])->assertOk();

        // Una enviada cuando aún no se pedía tampoco se publica con la última aprobación.
        TemplateDocumentReviewer::query()->where('template_id', $template)->delete();
        $this->actingAsUser($reviewer)->postJson("{$url}/approve-review")
            ->assertUnprocessable()->assertJsonValidationErrors('document_reviewers');

        $this->assertHeadStatus('in_review', $template);
    }

    /** @return array<string, array{string, string, string}> */
    public static function languages(): array
    {
        return [
            'castellano' => ['es', 'Falta un validador de la plantilla', 'puedes ser tú'],
            'valenciano' => ['va', 'Falta un validador de la plantilla', 'pots ser tu'],
            'inglés' => ['en', 'The template has no reviewer', 'it can be you'],
        ];
    }

    #[DataProvider('languages')]
    public function test_the_answer_says_what_is_missing_and_that_it_can_be_oneself(string $language, string $missing, string $oneself): void
    {
        $owner = $this->member();

        $message = (string) $this->actingAsUser($owner)
            ->postJson("/api/v1/templates/{$this->draftTemplate($owner)}/publish", ['changelog' => 'x'], ['Accept-Language' => $language])
            ->assertUnprocessable()->json('message');

        $this->assertStringContainsString($missing, $message);
        $this->assertStringContainsString($oneself, $message);
    }

    /** De principio a fin con una sola persona, por las rutas que usa el asistente y con los permisos justos. */
    public function test_the_author_can_be_the_only_reviewer(): void
    {
        $author = $this->seedUser([
            'template.show', 'template.create', 'template.assign-review', 'template.review', 'document.show', 'document.review', 'block.create',
        ]);
        $process = (string) Process::query()->forceCreate(['id' => (string) Str::uuid(), 'code' => 'PRC', 'name' => 'Proceso', 'alias' => 'proceso'])->id;
        $template = (string) $this->actingAsUser($author)->postJson('/api/v1/templates', [
            'process_id' => $process, 'name' => 'Compartida', 'visibility_level' => 'global',
            'delivery_deadline' => now()->addMonth()->toDateString(), 'document_delivery_deadline' => now()->addMonths(2)->toDateString(),
        ])->assertCreated()->json('data.id');
        $url = "/api/v1/templates/{$template}";
        $this->postJson("{$url}/blocks", ['title' => 'Objetivos', 'block_state' => 'editable'])->assertCreated();

        foreach (['reviewers' => 'reviewer-candidates', 'document-reviewers' => 'document-reviewer-candidates'] as $route => $candidates) {
            $this->assertContains($author, $this->getJson("/api/v1/users/{$candidates}?search=Usuario")->assertOk()->json('data.*.id'));
            $this->postJson("{$url}/{$route}", ['user_ids' => [$author]])->assertOk();
        }
        $this->postJson("{$url}/submit-review", ['changelog' => 'Primera versión'])->assertOk()->assertJsonPath('data.status', 'in_review');
        $this->postJson("{$url}/approve-review")->assertOk()->assertJsonPath('data.status', 'published');

        $this->assertHeadStatus('published', $template);
        $this->actingAsUser($this->seedUser(['template.show']))->getJson($url)->assertOk()->assertJsonPath('data.status', 'published');
    }

    public function test_a_published_personal_template_is_not_opened_to_others_without_reviewers(): void
    {
        $owner = $this->member();
        $template = $this->publishedTemplate($owner, ['visibility_level' => 'personal']);
        $url = "/api/v1/templates/{$template}";

        $this->actingAsUser($owner)->patchJson($url, ['visibility_level' => 'global'])
            ->assertUnprocessable()->assertJsonValidationErrors('reviewers');
        $this->assertSame('personal', $this->headSnapshot($template)['template']['visibility_level']);

        // En una versión nueva sí se prepara el cambio: se le pide al enviarla.
        $this->postJson("{$url}/new-version")->assertOk();
        $this->patchJson($url, ['visibility_level' => 'global'])->assertOk();
        $this->postJson("{$url}/submit-review", ['changelog' => 'Compartida'])->assertUnprocessable()->assertJsonValidationErrors('reviewers');
    }

    public function test_removing_the_last_reviewer_leaves_nothing_published(): void
    {
        $owner = $this->member();
        $template = $this->publishedTemplate($owner);
        $url = "/api/v1/templates/{$template}";
        $this->actingAsUser($owner)->postJson("{$url}/reviewers", ['user_ids' => []])->assertForbidden();

        $this->postJson("{$url}/new-version")->assertOk();
        $this->postJson("{$url}/reviewers", ['user_ids' => []])->assertOk();
        $this->postJson("{$url}/publish", ['changelog' => 'Sin validadores'])->assertUnprocessable()->assertJsonValidationErrors('reviewers');

        // Al descartar la versión nueva vuelven los de la publicada.
        $this->deleteJson("{$url}/versions/{$this->headVersionId($template)}")->assertOk();
        $this->assertDatabaseHas('template_reviewers', ['template_id' => $template, 'user_id' => $owner]);
    }

    /** Las publicadas así antes de la regla siguen igual; se les pide al publicar otra versión o una copia. */
    public function test_a_shared_template_already_published_without_reviewers_keeps_working(): void
    {
        $owner = $this->member();
        $template = $this->publishedTemplate($owner);
        $published = json_decode((string) DB::table('entity_versions')->where('id', $this->latestVersionId($template))->value('snapshot_data'), true);
        $this->seedPublishedVersion(Template::class, $template, $owner, ['reviewers' => ['template_reviewers' => [], 'document_reviewers' => []]] + $published, 2);
        TemplateReviewer::query()->where('template_id', $template)->forceDelete();
        TemplateDocumentReviewer::query()->where('template_id', $template)->delete();
        $url = "/api/v1/templates/{$template}";
        $refuses = fn (string $id): TestResponse => $this->postJson("/api/v1/templates/{$id}/publish", ['changelog' => 'x'])
            ->assertUnprocessable()->assertJsonValidationErrors('reviewers');

        $this->actingAsUser($this->seedUser(['template.show']))->getJson($url)->assertOk();
        $document = $this->draftDocument($template, $owner);
        $this->submitDocument($document, $owner);
        $this->assertHeadStatus('published', $document);
        $this->patchJson($url, ['name' => 'Otro nombre', 'visibility_level' => 'global'])->assertOk();

        $refuses((string) $this->postJson("{$url}/clone")->assertCreated()->json('data.id'));
        $this->postJson("{$url}/new-version")->assertOk();
        $refuses($template);
        $this->deleteJson("{$url}/versions/{$this->headVersionId($template)}")->assertOk();
        $this->assertHeadStatus('published', $template);
    }
}
