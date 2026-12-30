<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\TemplateDocumentReviewer;
use App\Models\TemplateReviewer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Maya\Messaging\Publishers\AuditPublisher;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\SeedsReviewWorkflow;
use Tests\TestCase;

/**
 * Lo que tiene que quedar en la auditoría, por HTTP: qué cambió, quién lo hizo y quién lo intentó.
 */
final class AuditTrailTest extends TestCase
{
    use RefreshDatabase;
    use SeedsReviewWorkflow;

    /** @var list<array{type: string, id: string, action: string, user: string, previous: mixed, new: mixed}> */
    private array $audited = [];

    private function recordAudit(): void
    {
        $this->mock(AuditPublisher::class)->shouldReceive('publish')->andReturnUsing(function (mixed ...$p): void {
            $this->audited[] = ['type' => $p[1], 'id' => $p[2], 'action' => $p[3], 'user' => $p[4], 'previous' => $p[6] ?? null, 'new' => $p[7] ?? null];
        });
    }

    /** @return list<array<string, mixed>> */
    private function audited(string $type, string $action): array
    {
        return array_values(array_filter($this->audited, fn (array $a): bool => $a['type'] === $type && $a['action'] === $action));
    }

    public function test_removing_a_share(): void
    {
        [$owner, $guest] = [$this->member(), $this->member()];
        $document = $this->draftDocument($this->publishedTemplate($owner), $owner);
        $this->actingAsUser($owner)->postJson("/api/v1/documents/{$document}/shares", ['user_id' => $guest, 'permission' => 'edit'])->assertCreated();
        $this->recordAudit();

        $this->deleteJson("/api/v1/documents/{$document}/shares/{$guest}")->assertNoContent();
        $this->deleteJson("/api/v1/documents/{$document}/shares/{$guest}")->assertNoContent();

        $this->assertDatabaseEmpty('document_shares');
        $removed = $this->audited('document_share', 'deleted');
        $this->assertCount(1, $removed);
        $this->assertSame($owner, $removed[0]['user']);
        $this->assertSame([$document, $guest, 'edit'], [$removed[0]['previous']['document_id'], $removed[0]['previous']['user_id'], $removed[0]['previous']['permission']]);
    }

    /** @return array<string, array{string, string, class-string}> */
    public static function reviewerLists(): array
    {
        return [
            'de la plantilla' => ['reviewers', 'template_reviewers', TemplateReviewer::class],
            'de sus documentos' => ['document-reviewers', 'document_reviewers', TemplateDocumentReviewer::class],
        ];
    }

    #[DataProvider('reviewerLists')]
    public function test_changing_who_reviews(string $route, string $list, string $model): void
    {
        [$owner, $first, $second] = [$this->member(), $this->member(), $this->member()];
        $template = $this->publishedTemplate($owner, ['visibility_level' => 'personal']);
        $this->actingAsUser($owner)->postJson("/api/v1/templates/{$template}/new-version")->assertSuccessful();
        $this->recordAudit();
        $url = "/api/v1/templates/{$template}/{$route}";
        $row = fn (string $userId, int $stage): array => ['user_id' => $userId, 'stage' => $stage];
        $changes = fn (): array => array_map(
            fn (array $a): array => [$a['id'], $a['user'], $a['previous'][$list], $a['new'][$list]],
            array_values(array_filter($this->audited('template', 'updated'), fn (array $a): bool => isset($a['new'][$list]))),
        );

        $this->postJson($url, ['user_ids' => [$first, $second]])->assertOk();
        $this->postJson($url, ['user_ids' => [$first, $second]])->assertOk();
        $this->postJson($url, ['user_ids' => []])->assertOk();

        $this->assertSame([
            [$template, $owner, [], [$row($first, 1), $row($second, 2)]],
            [$template, $owner, [$row($first, 1), $row($second, 2)], []],
        ], $changes());

        // Descartar el borrador también los cambia: vuelven los de la versión publicada.
        $model::query()->create(['template_id' => $template, 'stage' => 1, 'user_id' => $first]);
        $this->audited = [];
        $this->deleteJson("/api/v1/templates/{$template}/versions/{$this->headVersionId($template)}")->assertSuccessful();
        $this->assertSame([[$template, $owner, [$row($first, 1)], []]], $changes());
    }

    public function test_downloading_in_word(): void
    {
        [$owner, $reader] = [$this->member(), $this->member()];
        $document = $this->draftDocument($this->publishedTemplate($owner), $owner);
        $this->publishDocument($document, $owner);
        $this->recordAudit();

        $this->actingAsUser($reader)->get("/api/v1/documents/{$document}/export.docx")->assertOk();
        // Con una versión nueva en curso, el lector recibe la publicada.
        $this->actingAsUser($owner)->postJson("/api/v1/documents/{$document}/new-version")->assertSuccessful();
        $this->actingAsUser($reader)->get("/api/v1/documents/{$document}/export.docx")->assertOk();

        $this->assertSame([
            [$document, $reader, ['format' => 'docx']],
            [$document, $reader, ['format' => 'docx', 'version_id' => $this->latestVersionId($document), 'version_number' => 1]],
        ], array_map(fn (array $a): array => [$a['id'], $a['user'], $a['new']], $this->audited('document', 'downloaded')));
    }

    /** @return array<string, array{string, string, string}> */
    public static function deniedActions(): array
    {
        return [
            'publicar un documento ajeno' => ['document', 'publish', 'publish'],
            'cederlo' => ['document', 'delegate', 'delegate'],
            'enviarlo a validación' => ['document', 'submit', 'submit'],
            'publicar una plantilla ajena' => ['template', 'publish', 'publish'],
            'enviarla a validación' => ['template', 'submit-review', 'submitForReview'],
        ];
    }

    #[DataProvider('deniedActions')]
    public function test_rejected_attempts_on_what_belongs_to_others(string $type, string $route, string $ability): void
    {
        [$owner, $intruder] = [$this->member(), $this->member()];
        $template = $this->publishedTemplate($owner);
        $id = $template;
        if ($type === 'document') {
            $id = $this->draftDocument($template, $owner);
            $this->publishDocument($id, $owner);
        }
        $this->actingAsUser($owner)->postJson("/api/v1/{$type}s/{$id}/new-version")->assertSuccessful();
        $this->recordAudit();

        $this->actingAsUser($intruder)->postJson("/api/v1/{$type}s/{$id}/{$route}", ['changelog' => 'x', 'new_owner_id' => $intruder])->assertForbidden();

        $denied = $this->audited($type, 'sod_violation');
        $this->assertCount(1, $denied);
        $this->assertSame([$id, $intruder, $ability], [$denied[0]['id'], $denied[0]['user'], $denied[0]['new']['ability']]);
    }

    public function test_the_author_sending_a_template_twice_is_not_an_attempt_on_others(): void
    {
        $owner = $this->member();
        $template = $this->publishedTemplate($owner);
        $this->recordAudit();

        $this->actingAsUser($owner)->postJson("/api/v1/templates/{$template}/submit-review", ['changelog' => 'x'])->assertForbidden();

        $this->assertSame([], $this->audited('template', 'sod_violation'));
    }

    public function test_the_life_of_a_theme(): void
    {
        $author = $this->seedUser(['theme.index', 'theme.show', 'theme.create', 'theme.update', 'theme.publish', 'theme.delete']);
        $this->recordAudit();

        $theme = (string) $this->actingAsUser($author)->postJson('/api/v1/themes', ['name' => 'Tema'])->assertCreated()->json('data.id');
        $this->patchJson("/api/v1/themes/{$theme}", ['name' => 'Otro'])->assertOk();
        $this->postJson("/api/v1/themes/{$theme}/publish")->assertOk();
        $this->deleteJson("/api/v1/themes/{$theme}")->assertNoContent();

        $trail = array_values(array_filter($this->audited, fn (array $a): bool => $a['type'] === 'theme'));
        $this->assertSame(['created', 'updated', 'updated', 'deleted'], array_column($trail, 'action'));
        $this->assertSame([[$theme], [$author]], [array_unique(array_column($trail, 'id')), array_unique(array_column($trail, 'user'))]);
        $this->assertSame(['Otro', 'published'], [$trail[1]['new']['name'], $trail[2]['new']['status']]);
    }
}
