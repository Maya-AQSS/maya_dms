<?php

declare(strict_types=1);

namespace App\Notifications\Rules;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Translates a RuleConditions value object into a Laravel query builder scoped
 * to a single table.
 *
 * Security model:
 *  - `table`, `field` and the recipient column must be in ConditionCatalog.
 *  - Only `value` is bound as a parameterized query binding.
 */
final class ConditionCompiler
{
    /**
     * Build a query builder for `$table` filtered by `$conditions`.
     * All items must target the same table (v1 restriction).
     *
     * @throws InvalidArgumentException when a table or field is not in the catalog.
     */
    public function compile(RuleConditions $conditions): Builder
    {
        $table = $this->resolveTable($conditions);
        $query = DB::table($table);

        if ($conditions->logic === 'AND') {
            foreach ($conditions->items as $item) {
                $query = $this->applyItem($query, $item, 'and');
            }
        } else {
            $query->where(function (Builder $q) use ($conditions): void {
                foreach ($conditions->items as $item) {
                    $q = $this->applyItem($q, $item, 'or');
                }
            });
        }

        return $query;
    }

    /**
     * Column of the matched rows with the user to notify.
     *
     * @throws InvalidArgumentException when it is not a recipient column of the rule's table.
     */
    public function recipientColumn(RuleConditions $conditions, mixed $column): string
    {
        $table = $this->resolveTable($conditions);

        if (! in_array($column, ConditionCatalog::TABLES[$table]['recipients'], true)) {
            throw new InvalidArgumentException("recipient_column no admitida en la tabla '{$table}'.");
        }

        return $column;
    }

    /**
     * V1: all items must share the same table; returns that table name.
     *
     * @throws InvalidArgumentException
     */
    private function resolveTable(RuleConditions $conditions): string
    {
        $tables = array_unique(array_map(fn (ConditionItem $i) => $i->table, $conditions->items));

        if (count($tables) !== 1) {
            throw new InvalidArgumentException(
                'All condition items must target the same table (multi-table joins not supported in v1).'
            );
        }

        if (! isset(ConditionCatalog::TABLES[$tables[0]])) {
            throw new InvalidArgumentException("Table '{$tables[0]}' is not allowed in condition rules.");
        }

        return $tables[0];
    }

    private function applyItem(Builder $query, ConditionItem $item, string $boolean): Builder
    {
        $field = $item->field;
        $op = $item->op;

        if (! in_array($field, ConditionCatalog::TABLES[$item->table]['fields'], true)) {
            throw new InvalidArgumentException("Field '{$item->table}.{$field}' is not allowed in condition rules.");
        }

        return match (true) {
            $op === 'eq' => $query->where($field, '=', $item->value, $boolean),
            $op === 'ne' => $query->where($field, '!=', $item->value, $boolean),
            $op === 'gt' => $query->where($field, '>', $item->value, $boolean),
            $op === 'lt' => $query->where($field, '<', $item->value, $boolean),
            $op === 'gte' => $query->where($field, '>=', $item->value, $boolean),
            $op === 'lte' => $query->where($field, '<=', $item->value, $boolean),
            $op === 'contains' => $query->where($field, 'ilike', '%'.$item->value.'%', $boolean),
            $op === 'starts_with' => $query->where($field, 'ilike', $item->value.'%', $boolean),
            $op === 'ends_with' => $query->where($field, 'ilike', '%'.$item->value, $boolean),
            $op === 'in' => $query->whereIn($field, (array) $item->value, $boolean),
            $op === 'not_in' => $query->whereNotIn($field, (array) $item->value, $boolean),
            $op === 'is_null' => $query->whereNull($field, $boolean),
            $op === 'is_not_null' => $query->whereNotNull($field, $boolean),
            $op === 'older_than_days' => $query->where(
                $field, '<=', Carbon::now()->subDays((int) $item->value)->toDateTimeString(), $boolean
            ),
            $op === 'within_days' => $query->where(
                $field, '>=', Carbon::now()->subDays((int) $item->value)->toDateTimeString(), $boolean
            ),
            default => throw new InvalidArgumentException("Operator '{$op}' is not supported."),
        };
    }
}
