<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Exceptions\PermissionsUnavailableException;
use App\Repositories\Contracts\ResolvedPermissionReaderInterface;
use App\Support\StatementTimeout;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Lectura de permisos resueltos del usuario sobre la vista
 * `user_resolved_permissions` (FDW → `v_portal_user_permissions` en
 * maya_authorization, cross-app desde 2026-05-21).
 *
 * Devuelve TODOS los slugs del usuario en las 5 apps (incl. `*.login`)
 * para que el frontend pueda decidir acceso/redirect al portal sin
 * llamar a otra API.
 *
 * Se mantiene el patrón de caché (15 min) y la cláusula defensiva sobre
 * vistas en PostgreSQL (Schema::hasTable solo ve tablas base).
 */
class ResolvedPermissionReader implements ResolvedPermissionReaderInterface
{
    private const CACHE_PREFIX = 'user_permission_slugs:';

    private const CACHE_TTL_SECONDS = 900;

    private const VIEW_NAME = 'user_resolved_permissions';

    /** Más holgado que el del perfil: sin permisos, la petición se deniega. */
    private const STATEMENT_TIMEOUT_MS = 2000;

    /**
     * FDW puede fallar (auth DB inaccesible, mapping mal configurado, …): permisos vacíos en
     * lugar de un error en /me. El fallo ya queda registrado.
     *
     * @return list<string>
     */
    public function findPermissionSlugsByUserId(string $userId): array
    {
        try {
            return $this->findPermissionSlugsOrFail($userId);
        } catch (PermissionsUnavailableException) {
            return [];
        }
    }

    public function findPermissionSlugsOrFail(string $userId): array
    {
        $cacheKey = self::CACHE_PREFIX.$userId;

        $cached = Cache::get($cacheKey);
        if (is_array($cached) && $cached !== []) {
            return $cached;
        }

        // No persistir listas vacías: si la primera petición fue antes del
        // seed/sync, no queremos bloquear permisos reales hasta expirar.
        if (is_array($cached) && $cached === []) {
            Cache::forget($cacheKey);
        }

        if (! $this->catalogIsReadable()) {
            Log::error('user_resolved_permissions is missing', ['user_id' => $userId]);

            throw new PermissionsUnavailableException;
        }

        try {
            $slugs = StatementTimeout::run(self::STATEMENT_TIMEOUT_MS, static fn () => DB::table(self::VIEW_NAME)
                ->where('user_id', '=', $userId)
                ->orderBy('permission_slug')
                ->pluck('permission_slug'))
                ->unique()
                ->values()
                ->all();
        } catch (Throwable $e) {
            Log::warning('user_resolved_permissions read failed', [
                'user_id' => $userId,
                'error' => strtok($e->getMessage(), "\n"),
                'exception' => $e,
            ]);

            throw new PermissionsUnavailableException($e);
        }

        if ($slugs !== []) {
            Cache::put($cacheKey, $slugs, self::CACHE_TTL_SECONDS);
        }

        return $slugs;
    }

    public function forgetCachedSlugsForUser(string $userId): void
    {
        Cache::forget(self::CACHE_PREFIX.$userId);
    }

    /**
     * En local/producción `user_resolved_permissions` es una vista PostgreSQL
     * sobre FDW; {@see Schema::hasTable()} solo contempla tablas base y
     * devuelve false, lo que haría que nunca se consultaran filas.
     */
    private function catalogIsReadable(): bool
    {
        if (Schema::hasTable(self::VIEW_NAME)) {
            return true;
        }

        $connection = Schema::getConnection();

        if ($connection->getDriverName() !== 'pgsql') {
            return false;
        }

        $searchPath = (string) ($connection->getConfig('search_path') ?? 'public');
        $schema = trim(explode(',', $searchPath)[0], '" ');

        return $connection->selectOne(
            'select 1 as x from information_schema.views where table_schema = ? and table_name = ? limit 1',
            [$schema, self::VIEW_NAME],
        ) !== null;
    }
}
