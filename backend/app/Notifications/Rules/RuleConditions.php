<?php

declare(strict_types=1);

namespace App\Notifications\Rules;

use InvalidArgumentException;

/**
 * Typed value object parsed from the `conditions` JSONB column.
 *
 * Shape: { "logic": "AND"|"OR", "items": [ConditionItem, ...] }
 */
final readonly class RuleConditions
{
    /** @param list<ConditionItem> $items */
    public function __construct(
        public string $logic,
        public array $items,
    ) {}

    /**
     * @param  array<string, mixed>|null  $raw
     *
     * @throws InvalidArgumentException si falta alguna parte o está mal escrita.
     */
    public static function fromArray(?array $raw): self
    {
        $logic = $raw['logic'] ?? 'AND';
        if (! in_array($logic, ['AND', 'OR'], true)) {
            throw new InvalidArgumentException('Operador lógico de regla no válido: '.json_encode($logic));
        }

        $items = array_map(
            static fn (mixed $item): ConditionItem => ConditionItem::fromArray((array) $item),
            array_values((array) ($raw['items'] ?? [])),
        );
        if ($items === []) {
            throw new InvalidArgumentException('La regla no tiene condiciones.');
        }

        return new self($logic, $items);
    }
}
