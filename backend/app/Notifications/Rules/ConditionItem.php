<?php

declare(strict_types=1);

namespace App\Notifications\Rules;

use InvalidArgumentException;

/**
 * Single condition row: { table, field, op, value }.
 */
final readonly class ConditionItem
{
    /** @param string|int|list<string>|null $value */
    public function __construct(
        public string $table,
        public string $field,
        public string $op,
        public mixed $value,
    ) {}

    /**
     * Misma forma que valida el dashboard (ValidatesNotificationConditions).
     *
     * @param  array<string, mixed>  $raw
     *
     * @throws InvalidArgumentException Omitir una condición ampliaría la regla a más destinatarios.
     */
    public static function fromArray(array $raw): self
    {
        $table = trim((string) ($raw['table'] ?? ''));
        $field = trim((string) ($raw['field'] ?? ''));
        $op = (string) ($raw['op'] ?? '');

        $value = $raw['value'] ?? null;

        $isValid = $table !== '' && $field !== '' && match (true) {
            ! in_array($op, ConditionOperators::ALL, true) => false,
            in_array($op, ConditionOperators::NO_VALUE, true) => true,
            in_array($op, ConditionOperators::LIST_OPS, true) => is_array($value),
            in_array($op, ConditionOperators::DAYS_OPS, true) => is_int($value) && $value >= 0,
            default => is_scalar($value),
        };
        if (! $isValid) {
            throw new InvalidArgumentException('Condición de regla no válida: '.json_encode($raw));
        }

        return new self($table, $field, $op, $value);
    }
}
