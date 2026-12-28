<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Services\Contracts\TemplateServiceInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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

    public function test_a_shared_template_is_not_published_without_reviewers(): void
    {
        $this->markTestSkipped('Regla sin decidir: la documentación (F-03.5) y TemplatePolicyTest lo permiten; el envío a validación y el asistente, no.');

        $owner = $this->member();
        $template = $this->draftTemplate($owner);

        $this->actingAsUser($owner)->postJson("/api/v1/templates/{$template}/publish", ['changelog' => 'Sin validadores'])
            ->assertUnprocessable()->assertJsonValidationErrors('reviewers');
    }
}
