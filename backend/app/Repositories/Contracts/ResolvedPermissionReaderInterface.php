<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Exceptions\PermissionsUnavailableException;

interface ResolvedPermissionReaderInterface
{
    /**
     * Slugs de permiso resueltos para el usuario (vista `user_resolved_permissions`).
     *
     * Lee la vista FDW federada con maya_authorization
     * (`v_portal_user_permissions`, común a todas las apps), que expande la
     * jerarquía de roles + overrides con la columna `permission_slug`.
     *
     * Si no se pueden leer devuelve una lista vacía: se deniega, sin error.
     *
     * @return list<string>
     */
    public function findPermissionSlugsByUserId(string $userId): array;

    /**
     * Los mismos, para quien necesita distinguir «no tiene» de «no se sabe».
     *
     * @return list<string>
     *
     * @throws PermissionsUnavailableException
     */
    public function findPermissionSlugsOrFail(string $userId): array;

    /**
     * Invalida la caché de slugs de permiso para un usuario.
     */
    public function forgetCachedSlugsForUser(string $userId): void;
}
