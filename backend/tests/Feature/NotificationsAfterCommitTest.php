<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Document;
use App\Models\DocumentReview;
use App\Models\Template;
use App\Models\TemplateReviewer;
use App\Services\Contracts\DocumentServiceInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Maya\Messaging\Contracts\MessagePublisher;
use Maya\Messaging\Publishers\AuditPublisher;
use Maya\Messaging\Publishers\NotificationPublisher;
use Tests\Concerns\SeedsWorkingRevisions;
use Tests\TestCase;

/**
 * Los avisos salen cuando la transacción ya se ha confirmado: no se avisa de algo que se
 * deshace, ni queda abierta mientras responde RabbitMQ.
 */
final class NotificationsAfterCommitTest extends TestCase
{
    use RefreshDatabase;
    use SeedsWorkingRevisions;

    /** @var list<array{type: string, level: int}> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(MessagePublisher::class, new class($this->sent) implements MessagePublisher
        {
            /** @param list<array{type: string, level: int}> $sent */
            public function __construct(private array &$sent) {}

            public function publish(string $exchange, string $routingKey, array $payload, array $properties = []): void
            {
                if (isset($payload['recipient_keycloak_id'])) {
                    $this->sent[] = ['type' => $payload['type'], 'level' => DB::transactionLevel()];
                }
            }
        });
        $this->app->forgetInstance(NotificationPublisher::class);
    }

    private function assertSentOutsideTransactions(string ...$types): void
    {
        // El nivel 1 es la transacción de la propia prueba.
        $this->assertSame(array_map(fn (string $type): array => ['type' => $type, 'level' => 1], $types), $this->sent);
        $this->sent = [];
    }

    public function test_document_review_notifications(): void
    {
        $owner = $this->seedUser(['document.show']);
        $reviewer = $this->seedUser(['document.show', 'document.review']);
        $doc = $this->seedDocument($owner, 'draft', published: false);
        DB::table('template_document_reviewers')->insert(['template_id' => $doc['template']['template'], 'user_id' => $reviewer, 'stage' => 1]);
        $url = "/api/v1/documents/{$doc['document']}";
        $review = fn (): string => $url.'/reviews/'.DocumentReview::query()->where('document_id', $doc['document'])->where('status', 'pending')->value('id');

        $this->actingAsUser($owner)->postJson($url.'/submit', ['changelog' => 'envío'])->assertOk();
        $this->assertSentOutsideTransactions('document.validation_requested');

        $this->actingAsUser($reviewer)->postJson($review().'/reject', ['rejection_reason' => 'falta algo'])->assertOk();
        $this->assertSentOutsideTransactions('document.rejected');

        $this->actingAsUser($owner)->postJson($url.'/submit', ['changelog' => 'envío 2'])->assertOk();
        $this->sent = [];
        $this->actingAsUser($reviewer)->postJson($review().'/approve', ['changelog' => 'v1'])->assertOk();
        $this->assertSentOutsideTransactions('document.published');
    }

    public function test_direct_publication_notifications(): void
    {
        $owner = $this->seedUser(['document.show', 'template.create', 'template.show']);
        $submitted = $this->seedDocument($owner, 'draft', published: false)['document'];
        $this->actingAsUser($owner)->postJson("/api/v1/documents/{$submitted}/submit", ['changelog' => 'v1'])->assertOk();
        $this->assertSentOutsideTransactions('document.published');

        $published = $this->seedDocument($owner, 'draft', published: false)['document'];
        $this->actingAsUser($owner)->postJson("/api/v1/documents/{$published}/publish", ['changelog' => 'v1'])->assertOk();
        $this->assertSentOutsideTransactions('document.published');
    }

    public function test_template_review_notifications(): void
    {
        $creator = $this->seedUser(['template.create', 'template.show']);
        $reviewer = $this->seedUser(['template.review', 'template.show']);
        $template = $this->seedTemplate($creator, 'draft')['template'];
        TemplateReviewer::query()->forceCreate(['id' => (string) Str::uuid(), 'template_id' => $template, 'user_id' => $reviewer, 'stage' => 1, 'status' => 'pending']);
        DB::table('template_document_reviewers')->insert(['template_id' => $template, 'user_id' => $reviewer, 'stage' => 1]);

        $this->actingAsUser($creator)->postJson("/api/v1/templates/{$template}/submit-review", ['changelog' => 'envío'])->assertOk();
        $this->assertSentOutsideTransactions('template.validation_requested');

        $this->actingAsUser($reviewer)->postJson("/api/v1/templates/{$template}/approve-review", ['changelog' => 'v2'])->assertOk();
        $this->assertSentOutsideTransactions('template.published');
        $this->assertSame('published', Template::query()->withoutGlobalScopes()->findOrFail($template)->status);
    }

    public function test_nothing_is_sent_when_the_transaction_is_rolled_back(): void
    {
        $owner = $this->seedUser(['document.show']);
        $id = $this->seedDocument($owner, 'draft', published: false)['document'];
        $this->actingAsUser($owner)->getJson('/api/v1/documents/'.$id)->assertOk();

        DB::beginTransaction();
        app(DocumentServiceInterface::class)->submitToReview($id, $owner, 'v1');
        DB::rollBack();

        $this->assertSame([], $this->sent);
        $this->assertSame('draft', Document::query()->withoutGlobalScopes()->findOrFail($id)->status);
    }

    public function test_a_rolled_back_publication_is_not_audited(): void
    {
        $owner = $this->seedUser(['document.show']);
        $id = $this->seedDocument($owner, 'draft', published: false)['document'];
        $this->actingAsUser($owner)->getJson('/api/v1/documents/'.$id)->assertOk();
        $audited = [];
        $this->mock(AuditPublisher::class)->shouldReceive('publish')->andReturnUsing(function (mixed ...$payload) use (&$audited): void {
            $audited[] = $payload[3] ?? null;
        });
        $publish = fn () => app(DocumentServiceInterface::class)->submitToReview($id, $owner, 'v1');

        DB::beginTransaction();
        $publish();
        DB::rollBack();
        $this->assertNotContains('state_changed', $audited);

        $publish();
        $this->assertContains('state_changed', $audited);
    }
}
