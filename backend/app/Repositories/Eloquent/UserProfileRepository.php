<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Models\UserFdw;
use App\Repositories\Contracts\UserProfileRepositoryInterface;
use App\Support\StatementTimeout;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Repositorio de acceso a datos de perfil de usuario vía FDW (vista `users`).
 */
class UserProfileRepository implements UserProfileRepositoryInterface
{
    /**
     * Timeout en milisegundos de cada consulta FDW.
     * Si se excede, se lanza QueryException y el servicio usa fallback JWT.
     */
    private const STATEMENT_TIMEOUT_MS = 500;

    /**
     * Obtiene el perfil del usuario desde la vista FDW.
     * SIEMPRE filtra por user_id — nunca ejecuta SELECT sin filtro.
     *
     * @throws QueryException Si FDW no responde en STATEMENT_TIMEOUT_MS.
     */
    public function findById(string $userId): ?array
    {
        return StatementTimeout::run(self::STATEMENT_TIMEOUT_MS, function () use ($userId): ?array {
            $user = UserFdw::query()
                ->where('id', '=', $userId)
                ->first();

            if ($user === null) {
                return null;
            }

            return [
                'id' => $user->id,
                'email' => $user->email,
                'name' => $user->name,
            ];
        });
    }

    /**
     * IDs de tipos de estudio asignados al usuario.
     * SIEMPRE filtra por user_id.
     *
     * @return list<string>
     */
    public function findStudyTypeIdsByUserId(string $userId): array
    {
        return $this->assignedIds('user_study_types', 'study_type_id', $userId);
    }

    /**
     * IDs de estudios asignados al usuario.
     * SIEMPRE filtra por user_id.
     *
     * @return list<string>
     */
    public function findStudyIdsByUserId(string $userId): array
    {
        return $this->assignedIds('user_studies', 'study_id', $userId);
    }

    /**
     * IDs de módulos de curso asignados al usuario.
     * SIEMPRE filtra por user_id.
     *
     * @return list<string>
     */
    public function findModuleIdsByUserId(string $userId): array
    {
        return $this->assignedIds('user_course_modules', 'module_id', $userId);
    }

    /**
     * Obtiene los equipos a los que pertenece el usuario.
     * SIEMPRE filtra por user_id — nunca ejecuta JOIN sin filtro del usuario activo.
     */
    public function findTeamsByUserId(string $userId): array
    {
        $query = DB::table('team_members');

        // teams.id = VARCHAR (vista FDW); team_members.team_id = UUID en mocks → comparar como texto.
        if (DB::connection()->getDriverName() === 'pgsql') {
            $query->join('teams', DB::raw('teams.id::text'), '=', DB::raw('team_members.team_id::text'));
        } else {
            $query->join('teams', 'teams.id', '=', 'team_members.team_id');
        }

        $query
            ->where('team_members.user_id', '=', $userId)
            ->whereNull('teams.deleted_at')
            ->select([
                'teams.id',
                'teams.name',
                'teams.description',
                'team_members.role',
                'teams.is_department',
            ]);

        return StatementTimeout::run(self::STATEMENT_TIMEOUT_MS, static fn () => $query->get())
            ->map(static fn ($row) => [
                'id' => (string) $row->id,
                'name' => (string) $row->name,
                'description' => $row->description,
                'role' => (string) $row->role,
                'is_department' => (bool) ($row->is_department ?? false),
            ])
            ->values()
            ->all();
    }

    /** @return list<string> */
    private function assignedIds(string $table, string $column, string $userId): array
    {
        return StatementTimeout::run(self::STATEMENT_TIMEOUT_MS, static fn () => DB::table($table)
            ->where('user_id', '=', $userId)
            ->pluck($column))
            ->map(static fn ($id) => (string) $id)
            ->values()
            ->all();
    }
}
