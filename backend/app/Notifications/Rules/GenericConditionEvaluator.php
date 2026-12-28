<?php

declare(strict_types=1);

namespace App\Notifications\Rules;

use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Maya\Messaging\Publishers\NotificationPublisher;

/**
 * Generic scheduled rule evaluator driven entirely by the `conditions` JSONB
 * payload — no per-rule PHP code required.
 *
 * Recipient resolution (via `params.recipient_column`):
 *   - If the rule's `params` contain `recipient_column: "<col>"`, the evaluator
 *     reads that column from each matched row and sends one per-user notification.
 *   - If not set, it sends a single dashboard-scoped aggregate notification with
 *     `count` as the only param.
 *
 * Row cap: defaults to 500; override via `params.max_rows`.
 */
final class GenericConditionEvaluator implements ScheduledNotificationRule
{
    private const NOTIFICATION_TYPE = 'dms.generic_condition';

    private const DEFAULT_MAX_ROWS = 500;

    public function __construct(
        private readonly ConditionCompiler $compiler,
    ) {}

    public function evaluate(
        NotificationPublisher $publisher,
        array $params,
        string $severity,
        ?array $conditions = null,
    ): int {
        $query = $this->compiler->compile(RuleConditions::fromArray($conditions));

        $maxRows = max(1, (int) ($params['max_rows'] ?? self::DEFAULT_MAX_ROWS));
        $recipientCol = isset($params['recipient_column']) ? (string) $params['recipient_column'] : null;

        $rows = $query->limit($maxRows)->get();

        if ($rows->isEmpty()) {
            return 0;
        }

        if ($recipientCol !== null && ! property_exists($rows->first(), $recipientCol)) {
            throw new InvalidArgumentException("recipient_column '{$recipientCol}' no existe en la tabla de la regla.");
        }

        $count = 0;
        $failure = null;

        if ($recipientCol !== null) {
            foreach ($rows as $row) {
                $recipientId = $row->{$recipientCol} ?? null;
                if (! is_string($recipientId) || $recipientId === '') {
                    continue;
                }

                try {
                    $publisher->send(
                        type: self::NOTIFICATION_TYPE,
                        recipientId: $recipientId,
                        severity: $severity,
                        titleKey: 'notifications.'.self::NOTIFICATION_TYPE.'.title',
                        bodyKey: 'notifications.'.self::NOTIFICATION_TYPE.'.body',
                        params: ['count' => $rows->count()],
                        scope: 'user',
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
        } else {
            // Aggregate: single dashboard-scoped notification with the match count.
            try {
                $publisher->send(
                    type: self::NOTIFICATION_TYPE,
                    recipientId: '',
                    severity: $severity,
                    titleKey: 'notifications.'.self::NOTIFICATION_TYPE.'.title',
                    bodyKey: 'notifications.'.self::NOTIFICATION_TYPE.'.body',
                    params: ['count' => $rows->count()],
                    scope: 'dashboard',
                    channels: ['app'],
                    app: 'dms',
                );
                $count = 1;
            } catch (\Throwable $e) {
                $failure = $e;
                Log::error('notifications.generic_condition.publish_aggregate_failed', [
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
