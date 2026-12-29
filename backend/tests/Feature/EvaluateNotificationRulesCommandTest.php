<?php

declare(strict_types=1);

use App\Models\Document;
use App\Models\DocumentReview;
use App\Models\NotificationRuleRun;
use App\Models\Template;
use App\Models\TemplateReviewer;
use App\Notifications\Rules\ConditionCatalog;
use App\Notifications\Rules\PendingValidationsThresholdRule;
use App\Notifications\Rules\ValidationDeadlineApproachingRule;
use App\Repositories\Contracts\DocumentRepositoryInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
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

/**
 * @param  array<string, mixed>  $params
 * @param  array<string, mixed>|null  $conditions
 * @param  array<string, mixed>|null  $audience
 */
function activateNotificationRule(int $id, string $evaluatorKey, array $params, string $severity, ?array $conditions = null, string $cron = '0 7 * * *', ?array $audience = null): void
{
    DB::table('notification_rules')->insert([
        'id' => $id,
        'evaluator_key' => $evaluatorKey,
        'source_app' => config('messaging.app'),
        'params' => json_encode($params),
        'conditions' => $conditions !== null ? json_encode($conditions) : null,
        'schedule_cron' => $cron,
        'audience' => $audience !== null ? json_encode($audience) : null,
        'severity' => $severity,
    ]);
}

/** @param array<string, mixed> $attributes */
function makeTemplateReviewer(string $userId, array $attributes = []): void
{
    TemplateReviewer::query()->forceCreate([
        'id' => (string) Str::uuid(), 'template_id' => test()->templateId, 'user_id' => $userId, 'stage' => 1, 'status' => 'pending', ...$attributes,
    ]);
}

/** Una persona activa en cada sitio al que puede dirigirse una regla, otra fuera y otra de baja. */
function seedRuleAudience(): void
{
    foreach (['dentro' => true, 'fuera' => true, 'de-baja' => false] as $id => $active) {
        DB::table('users')->insert(['id' => $id, 'name' => $id, 'email' => "{$id}@example.org", 'is_active' => $active]);
    }
    foreach (['team_members' => 'team_id', 'user_study_types' => 'study_type_id', 'user_studies' => 'study_id', 'user_course_modules' => 'module_id'] as $table => $column) {
        foreach (['dentro' => '7', 'de-baja' => '7', 'fuera' => '8'] as $userId => $group) {
            DB::table($table)->insert(['id' => "{$table}-{$userId}", 'user_id' => $userId, $column => $group]);
        }
    }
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

    makeRuleDocument(['title' => 'Vence hoy', 'delivery_deadline' => '2026-03-10 00:00:00', 'owner_id' => 'owner-hoy']);
    $dueSoon = makeRuleDocument(['title' => 'Vence pronto', 'delivery_deadline' => '2026-03-13 00:00:00']);
    makeRuleDocument(['title' => 'Ya vencido', 'delivery_deadline' => '2026-03-09 00:00:00']);
    makeRuleDocument(['title' => 'Vence más tarde', 'delivery_deadline' => '2026-03-20 00:00:00']);
    makeRuleDocument(['title' => 'Publicado', 'delivery_deadline' => '2026-03-13 00:00:00', 'status' => 'published']);

    $this->artisan('notifications:evaluate-rules')
        ->expectsOutput('[ok] rule #1 dms.validation_deadline_approaching: 2')
        ->assertSuccessful();

    $byRecipient = array_column($this->transport->payloads, null, 'recipient_keycloak_id');
    expect(array_keys($byRecipient))->toEqualCanonicalizing(['owner-hoy', 'owner-1'])
        ->and($byRecipient['owner-1'])->toMatchArray([
            'type' => 'dms.validation_deadline_approaching',
            'recipient_keycloak_id' => 'owner-1',
            'severity' => 'high',
        ])
        ->and((array) $byRecipient['owner-1']['params'])->toBe([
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

it('records a rule that fails, exits with an error and still runs the others', function (string $evaluator, string $class, string $method) {
    $this->app->when($class)->needs(DocumentRepositoryInterface::class)->give(
        fn () => Mockery::mock(DocumentRepositoryInterface::class, fn ($mock) => $mock->shouldReceive($method)->andThrow(new RuntimeException("sin base de datos\nDETAIL:  Key (email)=(ana@example.org) already exists."))),
    );
    activateNotificationRule(1, $evaluator, [], 'high');
    TemplateReviewer::query()->forceCreate([
        'id' => (string) Str::uuid(), 'template_id' => $this->templateId, 'user_id' => 'revisor', 'stage' => 1, 'status' => 'pending',
    ]);
    activateNotificationRule(2, 'dms.generic_condition', ['recipient_column' => 'user_id'], 'low', [
        'logic' => 'AND', 'items' => [['table' => 'template_reviewers', 'field' => 'stage', 'op' => 'eq', 'value' => 1]],
    ]);
    Log::spy();

    $this->artisan('notifications:evaluate-rules')->assertFailed();

    Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context) => $message === 'notifications.rule_execution_failed'
        && $context['rule_id'] === 1 && $context['exception'] instanceof RuntimeException && $context['error'] === 'sin base de datos');
    expect(NotificationRuleRun::query()->pluck('rule_id')->all())->toBe([2])
        ->and(array_column($this->transport->payloads, 'recipient_keycloak_id'))->toBe(['revisor']);
})->with([
    'plazos' => ['dms.validation_deadline_approaching', ValidationDeadlineApproachingRule::class, 'findApproachingDeadline'],
    'validaciones pendientes' => ['dms.pending_validations_threshold', PendingValidationsThresholdRule::class, 'reviewersWithPendingReviewsAbove'],
]);

it('does not run a condition rule that is badly written', function (array $params, ?array $conditions) {
    foreach (['pendiente' => 'pending', 'ya-aprobo' => 'approved'] as $userId => $status) {
        TemplateReviewer::query()->forceCreate([
            'id' => (string) Str::uuid(), 'template_id' => $this->templateId, 'user_id' => $userId, 'stage' => 1, 'status' => $status,
        ]);
    }
    activateNotificationRule(3, 'dms.generic_condition', $params, 'low', $conditions);
    Log::spy();

    $this->artisan('notifications:evaluate-rules')->assertFailed();

    Log::shouldHaveReceived('error')->once();
    expect($this->transport->payloads)->toBe([])->and(NotificationRuleRun::query()->count())->toBe(0);
})->with(function () {
    $item = fn (string $field, string $op, mixed $value = null) => ['table' => 'template_reviewers', 'field' => $field, 'op' => $op, 'value' => $value];
    $toUser = ['recipient_column' => 'user_id'];

    return [
        'operador desconocido' => [$toUser, ['logic' => 'AND', 'items' => [$item('stage', 'eq', 1), $item('status', 'equals', 'pending')]]],
        'días sin valor' => [$toUser, ['logic' => 'AND', 'items' => [$item('created_at', 'older_than_days')]]],
        'operador lógico desconocido' => [$toUser, ['logic' => 'or', 'items' => [$item('stage', 'eq', 1)]]],
        'sin condiciones' => [$toUser, null],
        'tabla no admitida' => [$toUser, ['logic' => 'AND', 'items' => [['table' => 'users', 'field' => 'id', 'op' => 'is_not_null']]]],
        'campo con contenido' => [$toUser, ['logic' => 'AND', 'items' => [['table' => 'document_blocks', 'field' => 'content', 'op' => 'is_not_null']]]],
        'campo no admitido junto a otro que sí' => [$toUser, ['logic' => 'OR', 'items' => [$item('stage', 'eq', 1), $item('template_id', 'is_not_null')]]],
        'columna de destinatario que no es de una persona' => [['recipient_column' => 'status'], ['logic' => 'AND', 'items' => [$item('stage', 'eq', 1)]]],
        'columna de destinatario que es una lista' => [['recipient_column' => ['user_id']], ['logic' => 'AND', 'items' => [$item('stage', 'eq', 1)]]],
        'columna de destinatario inexistente' => [['recipient_column' => 'reviewer_id'], ['logic' => 'AND', 'items' => [$item('stage', 'eq', 1)]]],
    ];
});

it('runs a condition rule that is well written', function () {
    foreach (['pendiente' => 'pending', 'ya-aprobo' => 'approved'] as $userId => $status) {
        TemplateReviewer::query()->forceCreate([
            'id' => (string) Str::uuid(), 'template_id' => $this->templateId, 'user_id' => $userId, 'stage' => 1, 'status' => $status,
        ]);
    }
    activateNotificationRule(3, 'dms.generic_condition', ['recipient_column' => 'user_id'], 'low', ['logic' => 'AND', 'items' => [
        ['table' => 'template_reviewers', 'field' => 'status', 'op' => 'in', 'value' => ['pending']],
        ['table' => 'template_reviewers', 'field' => 'user_id', 'op' => 'is_not_null'],
    ]]);

    $this->artisan('notifications:evaluate-rules')->assertSuccessful();

    expect(array_column($this->transport->payloads, 'recipient_keycloak_id'))->toBe(['pendiente']);
});

it('sends each person one notification with their own match count', function () {
    foreach (['ana', 'luis', 'ana', '42', 'ana'] as $reviewerId) {
        DocumentReview::query()->forceCreate([
            'id' => (string) Str::uuid(), 'document_id' => makeRuleDocument(), 'reviewer_id' => $reviewerId, 'stage' => 1, 'status' => 'pending',
        ]);
    }
    activateNotificationRule(3, 'dms.generic_condition', ['recipient_column' => 'reviewer_id'], 'low', ['logic' => 'AND', 'items' => [
        ['table' => 'document_reviews', 'field' => 'status', 'op' => 'eq', 'value' => 'pending'],
    ]]);

    $this->artisan('notifications:evaluate-rules')->assertSuccessful();

    $sent = array_map(fn (array $payload) => [$payload['recipient_keycloak_id'], ((array) $payload['params'])['count']], $this->transport->payloads);
    sort($sent);
    expect($sent)->toBe([['42', 1], ['ana', 3], ['luis', 1]]);
});

it('leaves a trace of the rules it will never run', function (string $evaluator, string $cron, string $message) {
    activateNotificationRule(4, $evaluator, [], 'low', cron: $cron);
    Log::spy();

    $this->artisan('notifications:evaluate-rules')->assertSuccessful();

    Log::shouldHaveReceived('warning')->once()->with($message, Mockery::on(fn (array $context) => $context['rule_id'] === 4));
})->with([
    'cron mal escrito' => ['dms.pending_validations_threshold', '0 7 * *', 'notifications.rule_invalid_cron'],
    'evaluador desconocido' => ['dms.no_existe', '0 7 * * *', 'notifications.rule_without_evaluator'],
]);

it('does not count a rule as executed when no notification could be sent', function (string $evaluator, array $params, ?array $conditions) {
    makeRuleDocument(['delivery_deadline' => '2026-03-13 00:00:00', 'status' => 'in_review']);
    foreach (Document::query()->withoutGlobalScopes()->pluck('id') as $documentId) {
        foreach (['revisor-1', 'revisor-2'] as $reviewerId) {
            DocumentReview::query()->forceCreate([
                'id' => (string) Str::uuid(), 'document_id' => $documentId, 'reviewer_id' => $reviewerId, 'stage' => 1, 'status' => 'pending',
            ]);
        }
    }
    TemplateReviewer::query()->forceCreate([
        'id' => (string) Str::uuid(), 'template_id' => $this->templateId, 'user_id' => 'revisor-1', 'stage' => 1, 'status' => 'pending',
    ]);
    activateNotificationRule(5, $evaluator, $params, 'gravisima', $conditions);

    $this->artisan('notifications:evaluate-rules')->assertFailed();
    expect(NotificationRuleRun::query()->count())->toBe(0);

    DB::table('notification_rules')->where('id', 5)->update(['severity' => 'low']);
    $this->artisan('notifications:evaluate-rules')->assertSuccessful();
    expect(NotificationRuleRun::query()->pluck('rule_id')->all())->toBe([5])
        ->and($this->transport->payloads)->not->toBe([]);
})->with([
    'plazos' => ['dms.validation_deadline_approaching', ['days' => 7], null],
    'validaciones pendientes' => ['dms.pending_validations_threshold', ['threshold' => 0], null],
    'condición, por destinatario' => ['dms.generic_condition', ['recipient_column' => 'user_id'], ['logic' => 'AND', 'items' => [['table' => 'template_reviewers', 'field' => 'stage', 'op' => 'eq', 'value' => 1]]]],
    'condición, en conjunto' => ['dms.generic_condition', [], ['logic' => 'AND', 'items' => [['table' => 'template_reviewers', 'field' => 'stage', 'op' => 'eq', 'value' => 1]]]],
]);

it('counts a rule as executed when at least one notification was sent', function () {
    activateNotificationRule(6, 'dms.validation_deadline_approaching', ['days' => 7], 'low');
    makeRuleDocument(['owner_id' => 'falla', 'delivery_deadline' => '2026-03-13 00:00:00']);
    makeRuleDocument(['owner_id' => 'recibe', 'delivery_deadline' => '2026-03-13 00:00:00']);
    $sent = [];
    $this->mock(NotificationPublisher::class)->shouldReceive('send')->andReturnUsing(function (string $type, ?string $recipientId) use (&$sent): void {
        $recipientId === 'falla' ? throw new RuntimeException('no llega') : $sent[] = $recipientId;
    });

    $this->artisan('notifications:evaluate-rules')->assertSuccessful();

    expect($sent)->toBe(['recibe'])->and(NotificationRuleRun::query()->pluck('rule_id')->all())->toBe([6]);
});

it('only lets a condition look at existing columns that hold no text', function () {
    $textTypes = ['text', 'json', 'jsonb'];

    foreach (ConditionCatalog::TABLES as $table => ['fields' => $fields, 'recipients' => $recipients]) {
        $columns = array_column(Schema::getColumns($table), 'type_name', 'name');

        expect(array_diff($fields, array_keys($columns)))->toBe([], $table)
            ->and(array_intersect(array_intersect_key($columns, array_flip($fields)), $textTypes))->toBe([], $table)
            ->and(array_diff($recipients, $fields))->toBe([], $table);
    }
});

it('never reads more rows than the maximum', function () {
    foreach (range(1, 1001) as $n) {
        $rows[] = ['id' => (string) Str::uuid(), 'template_id' => $this->templateId, 'user_id' => "u{$n}", 'stage' => 1, 'status' => 'pending'];
    }
    DB::table('template_reviewers')->insert($rows);
    activateNotificationRule(7, 'dms.generic_condition', ['max_rows' => 999999999], 'low', ['logic' => 'AND', 'items' => [
        ['table' => 'template_reviewers', 'field' => 'stage', 'op' => 'eq', 'value' => 1],
    ]]);

    $this->artisan('notifications:evaluate-rules')->assertSuccessful();

    expect((array) $this->transport->payloads[0]['params'])->toBe(['count' => 1000]);
});

it('only notifies the audience of the rule', function (string $evaluator, array $params, ?array $conditions, array $audience) {
    seedRuleAudience();
    foreach (['dentro', 'fuera', 'de-baja'] as $userId) {
        makeTemplateReviewer($userId);
        DocumentReview::query()->forceCreate([
            'id' => (string) Str::uuid(), 'reviewer_id' => $userId, 'stage' => 1, 'status' => 'pending',
            'document_id' => makeRuleDocument(['owner_id' => $userId, 'status' => 'in_review', 'delivery_deadline' => '2026-03-13 00:00:00']),
        ]);
    }
    activateNotificationRule(8, $evaluator, $params, 'low', $conditions, audience: $audience);

    $this->artisan('notifications:evaluate-rules')->assertSuccessful();

    expect(array_column($this->transport->payloads, 'recipient_keycloak_id'))->toBe(['dentro'])
        ->and($this->transport->payloads[0]['scope'])->toBe('user');
})->with(function () {
    $conditions = ['logic' => 'AND', 'items' => [['table' => 'template_reviewers', 'field' => 'stage', 'op' => 'eq', 'value' => 1]]];
    $rules = [
        'plazos' => ['dms.validation_deadline_approaching', ['days' => 7], null],
        'validaciones pendientes' => ['dms.pending_validations_threshold', ['threshold' => 0], null],
        'condición, por destinatario' => ['dms.generic_condition', ['recipient_column' => 'user_id'], $conditions],
        'condición, en conjunto' => ['dms.generic_condition', [], $conditions],
    ];
    $audiences = [
        'equipo' => ['audience_kind' => 'team', 'audience_team_id' => '7'],
        'tipo de estudio' => ['audience_kind' => 'academic', 'academic_level' => 'study_type', 'audience_study_type_id' => '7'],
        'estudio' => ['audience_kind' => 'academic', 'academic_level' => 'study', 'audience_study_id' => '7'],
        'módulo' => ['audience_kind' => 'academic', 'academic_level' => 'module', 'audience_module_id' => '7'],
    ];

    foreach ($rules as $rule => $data) {
        foreach ($rule === 'condición, por destinatario' ? $audiences : ['equipo' => $audiences['equipo']] as $name => $audience) {
            yield "{$rule}, {$name}" => [...$data, ['notify_all' => false, ...$audience]];
        }
    }
});

it('a rule for everyone still reaches everyone', function (?array $audience, array $params, array $recipients) {
    seedRuleAudience();
    makeTemplateReviewer('dentro');
    makeTemplateReviewer('fuera');
    activateNotificationRule(9, 'dms.generic_condition', $params, 'low', ['logic' => 'AND', 'items' => [
        ['table' => 'template_reviewers', 'field' => 'stage', 'op' => 'eq', 'value' => 1],
    ]], audience: $audience);

    $this->artisan('notifications:evaluate-rules')->assertSuccessful();

    expect(array_column($this->transport->payloads, 'recipient_keycloak_id'))->toEqualCanonicalizing($recipients);
})->with([
    'sin audiencia, por destinatario' => [null, ['recipient_column' => 'user_id'], ['dentro', 'fuera']],
    'para todos, por destinatario' => [['notify_all' => true], ['recipient_column' => 'user_id'], ['dentro', 'fuera']],
    'para todos, en conjunto' => [['notify_all' => true, 'audience_kind' => null], [], ['']],
]);

it('notifies nobody when the audience cannot be understood', function (array $audience) {
    seedRuleAudience();
    makeTemplateReviewer('dentro');
    activateNotificationRule(10, 'dms.generic_condition', ['recipient_column' => 'user_id'], 'low', ['logic' => 'AND', 'items' => [
        ['table' => 'template_reviewers', 'field' => 'stage', 'op' => 'eq', 'value' => 1],
    ]], audience: $audience);

    $this->artisan('notifications:evaluate-rules')->assertFailed();

    expect($this->transport->payloads)->toBe([]);
})->with([
    'vacía' => [[]],
    'un grupo desconocido' => [['notify_all' => false, 'audience_kind' => 'role']],
    'equipo sin decir cuál' => [['notify_all' => false, 'audience_kind' => 'team', 'audience_team_id' => null]],
    'nivel académico desconocido' => [['notify_all' => false, 'audience_kind' => 'academic', 'academic_level' => 'course']],
]);
