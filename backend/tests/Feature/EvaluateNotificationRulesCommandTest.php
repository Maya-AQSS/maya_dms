<?php

declare(strict_types=1);

use App\Models\Document;
use App\Models\DocumentReview;
use App\Models\NotificationRuleRun;
use App\Models\Template;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Maya\Messaging\Contracts\MessagePublisher;
use Maya\Messaging\Publishers\NotificationPublisher;

uses(RefreshDatabase::class);

/*
 * Ejecuta `notifications:evaluate-rules` de principio a fin, cargando la clase real de cada
 * regla: una firma incompatible con ScheduledNotificationRule es un error fatal de PHP al
 * cargar la clase, que el try/catch del comando no puede capturar.
 */

beforeEach(function () {
    $this->travelTo('2026-03-10 07:00:00');

    // Transporte en memoria: el NotificationPublisher real compone el mensaje, nada sale a RabbitMQ.
    $this->transport = new class implements MessagePublisher
    {
        /** @var list<array<string, mixed>> */
        public array $payloads = [];

        public function publish(string $exchange, string $routingKey, array $payload, array $properties = []): void
        {
            $this->payloads[] = $payload;
        }
    };
    $this->app->instance(MessagePublisher::class, $this->transport);
    $this->app->forgetInstance(NotificationPublisher::class);

    $this->templateId = (string) Str::uuid();
    Template::query()->forceCreate([
        'id' => $this->templateId,
        'name' => 'Plantilla ancla',
        'visibility_level' => 'personal',
        'created_by' => 'owner-1',
        'status' => 'published',
        'review_stages' => 0,
        'review_mode' => 'sequential',
    ]);
});

/** @param array<string, mixed> $params */
function activateNotificationRule(int $id, string $evaluatorKey, array $params, string $severity): void
{
    DB::table('notification_rules')->insert([
        'id' => $id,
        'evaluator_key' => $evaluatorKey,
        'source_app' => config('messaging.app'),
        'params' => json_encode($params),
        'conditions' => null,
        'schedule_cron' => '0 7 * * *',
        'severity' => $severity,
    ]);
}

/** @param array<string, mixed> $attributes */
function makeRuleDocument(array $attributes = []): string
{
    $id = (string) Str::uuid();
    Document::query()->forceCreate(array_merge([
        'id' => $id,
        'template_id' => test()->templateId,
        'title' => 'Documento',
        'created_by' => 'owner-1',
        'owner_id' => 'owner-1',
        'status' => 'draft',
        'delivery_deadline' => null,
    ], $attributes));

    return $id;
}

it('notifies owners of unpublished documents whose validation deadline is approaching', function () {
    activateNotificationRule(1, 'dms.validation_deadline_approaching', ['days' => 7], 'high');

    $dueSoon = makeRuleDocument(['title' => 'Vence pronto', 'delivery_deadline' => '2026-03-13 00:00:00']);
    makeRuleDocument(['title' => 'Ya vencido', 'delivery_deadline' => '2026-03-09 00:00:00']);
    makeRuleDocument(['title' => 'Vence más tarde', 'delivery_deadline' => '2026-03-20 00:00:00']);
    makeRuleDocument(['title' => 'Publicado', 'delivery_deadline' => '2026-03-13 00:00:00', 'status' => 'published']);

    $this->artisan('notifications:evaluate-rules')
        ->expectsOutput('[ok] rule #1 dms.validation_deadline_approaching: 1')
        ->assertSuccessful();

    expect($this->transport->payloads)->toHaveCount(1)
        ->and($this->transport->payloads[0])->toMatchArray([
            'type' => 'dms.validation_deadline_approaching',
            'recipient_keycloak_id' => 'owner-1',
            'severity' => 'high',
        ])
        ->and((array) $this->transport->payloads[0]['params'])->toBe([
            'document_id' => $dueSoon,
            'document_title' => 'Vence pronto',
            'deadline' => '2026-03-13 00:00:00',
        ])
        ->and(NotificationRuleRun::query()->find(1)?->last_run_at?->toDateTimeString())->toBe('2026-03-10 07:00:00');
});

it('notifies reviewers whose pending reviews exceed the threshold', function () {
    activateNotificationRule(2, 'dms.pending_validations_threshold', ['threshold' => 1], 'medium');

    foreach (['reviewer-over', 'reviewer-over', 'reviewer-within'] as $reviewerId) {
        DocumentReview::query()->forceCreate([
            'id' => (string) Str::uuid(),
            'document_id' => makeRuleDocument(['status' => 'in_review']),
            'reviewer_id' => $reviewerId,
            'stage' => 1,
            'status' => 'pending',
        ]);
    }

    $this->artisan('notifications:evaluate-rules')
        ->expectsOutput('[ok] rule #2 dms.pending_validations_threshold: 1')
        ->assertSuccessful();

    expect($this->transport->payloads)->toHaveCount(1)
        ->and($this->transport->payloads[0])->toMatchArray([
            'type' => 'dms.pending_validations_threshold',
            'recipient_keycloak_id' => 'reviewer-over',
            'severity' => 'medium',
        ])
        ->and((array) $this->transport->payloads[0]['params'])->toBe(['count' => 2]);
});
