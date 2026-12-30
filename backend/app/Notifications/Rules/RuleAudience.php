<?php

declare(strict_types=1);

namespace App\Notifications\Rules;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * A quién puede llegar una regla, según la audiencia elegida en el dashboard. Los grupos salen de las
 * mismas vistas de Odoo, y con la misma regla, que las alertas del panel (AlertAudienceRepository).
 */
final readonly class RuleAudience
{
    /** @param list<string>|null $members null: todos */
    private function __construct(private ?array $members) {}

    public static function everyone(): self
    {
        return new self(null);
    }

    /**
     * Las reglas iniciales no llevan audiencia: van a todos.
     *
     * @param  array<string, mixed>|null  $audience
     *
     * @throws InvalidArgumentException si no se entiende: ante la duda, la regla no avisa a nadie.
     */
    public static function fromArray(?array $audience): self
    {
        if ($audience === null || ($audience['notify_all'] ?? null) === true) {
            return self::everyone();
        }

        [$table, $column, $idKey] = match ([$audience['audience_kind'] ?? null, $audience['academic_level'] ?? null]) {
            ['team', null] => ['team_members', 'team_id', 'audience_team_id'],
            ['academic', 'study_type'] => ['user_study_types', 'study_type_id', 'audience_study_type_id'],
            ['academic', 'study'] => ['user_studies', 'study_id', 'audience_study_id'],
            ['academic', 'module'] => ['user_course_modules', 'module_id', 'audience_module_id'],
            default => throw new InvalidArgumentException('Audiencia de regla no válida.'),
        };

        $groupId = $audience[$idKey] ?? null;
        if (! is_scalar($groupId) || (string) $groupId === '') {
            throw new InvalidArgumentException("Audiencia de regla sin {$idKey}.");
        }

        return new self(User::query()
            ->where('is_active', true)
            ->whereIn('id', DB::table($table)->where($column, (string) $groupId)->select('user_id'))
            ->orderBy('id')
            ->pluck('id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all());
    }

    /** @return list<string>|null null: todos */
    public function members(): ?array
    {
        return $this->members;
    }

    public function includes(string $userId): bool
    {
        return $this->members === null || in_array($userId, $this->members, true);
    }
}
