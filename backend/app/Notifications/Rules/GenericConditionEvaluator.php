<?php

declare(strict_types=1);

namespace App\Notifications\Rules;

use Illuminate\Support\Facades\Log;
use Maya\Messaging\Publishers\NotificationPublisher;

/**
 * Generic scheduled rule evaluator driven entirely by the `conditions` JSONB
 * payload — no per-rule PHP code required.
 *
 * Recipients:
 *   - With `params.recipient_column` (see ConditionCatalog), one notification per person in that
 *     column, with their own match count. Rows of users outside the rule's audience do not count.
 *   - Without it, the match count goes to the shared dashboard channel or, when the
 *     rule is limited to a group, to each of its members.
 *
 * Row cap: `params.max_rows`, 500 by default and never above MAX_ROWS.
 */
final class GenericConditionEvaluator implements ScheduledNotificationRule
{
    private const NOTIFICATION_TYPE = 'dms.generic_condition';

    private const DEFAULT_MAX_ROWS = 500;

    /** El mismo que admite el dashboard al guardar la regla. */
    private const MAX_ROWS = 1000;

    public function __construct(
        private readonly ConditionCompiler $compiler,
    ) {}

    public function evaluate(
        NotificationPublisher $publisher,
        array $params,
        string $severity,
        RuleAudience $audience,
        ?array $conditions = null,
    ): int {
        $ruleConditions = RuleConditions::fromArray($conditions);
        $query = $this->compiler->compile($ruleConditions);
        $members = $audience->members();

        $recipientCol = isset($params['recipient_column'])
            ? $this->compiler->recipientColumn($ruleConditions, $params['recipient_column'])
            : null;

        if ($recipientCol !== null && $members !== null) {
            $query->whereIn($recipientCol, $members);
        }

        $matches = $query
            ->limit(min(max(1, (int) ($params['max_rows'] ?? self::DEFAULT_MAX_ROWS)), self::MAX_ROWS))
            ->pluck($recipientCol ?? $ruleConditions->items[0]->field);

        if ($matches->isEmpty()) {
            return 0;
        }

        // Destinatario => coincidencias. '' es el canal común del dashboard.
        $recipients = $recipientCol !== null
            ? $matches->filter(static fn (mixed $id): bool => is_string($id) && $id !== '')->countBy()->all()
            : array_fill_keys($members ?? [''], $matches->count());

        $count = 0;
        $failure = null;

        foreach ($recipients as $recipientId => $matchCount) {
            $recipientId = (string) $recipientId; // un id numérico vuelve como entero al ser clave

            try {
                $publisher->send(
                    type: self::NOTIFICATION_TYPE,
                    recipientId: $recipientId,
                    severity: $severity,
                    titleKey: 'notifications.'.self::NOTIFICATION_TYPE.'.title',
                    bodyKey: 'notifications.'.self::NOTIFICATION_TYPE.'.body',
                    params: ['count' => $matchCount],
                    scope: $recipientId === '' ? 'dashboard' : 'user',
                    channels: ['app'],
                    app: 'dms',
                );
                $count++;
            } catch (\Throwable $e) {
                $failure = $e;
                Log::warning('notifications.generic_condition.publish_failed', [
                    'recipient_id' => $recipientId,
                    'error' => strtok($e->getMessage(), "\n"),
                    'exception' => $e,
                ]);
            }
        }

        // Si no ha salido ninguno, la regla no cuenta como ejecutada.
        if ($count === 0 && $failure !== null) {
            throw $failure;
        }

        return $count;
    }
}
