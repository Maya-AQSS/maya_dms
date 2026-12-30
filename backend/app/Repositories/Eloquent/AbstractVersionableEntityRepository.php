<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Models\EntityVersion;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Base class for versionable entity repositories (Document, Template).
 *
 * Centralises the subset of methods that are structurally identical across
 * Document and Template domains. Domain-specific logic (model classes, FK
 * column names, error messages) is resolved via small abstract helpers.
 *
 * Methods deliberately NOT unified here:
 *  - normalizeHeadSnapshotUpdates(): private and differs per domain (different keys).
 *  - markFavorite/unmarkFavorite: live in UserFavoriteRepository, not in these repos.
 */
abstract class AbstractVersionableEntityRepository
{
    // ─── Abstract helpers ─────────────────────────────────────────────────────

    /**
     * Locate the entity by its primary key or throw ModelNotFoundException.
     * Implemented by each concrete repo with the correct Model and eager-loads.
     * Declared public so that concrete signatures (returning a narrower Model subtype)
     * are covariant-compatible and visible from the repository interface.
     */
    abstract public function findOrFail(string $id): Model;

    /**
     * Return the Eloquent model class used to query pending review stages.
     * E.g. DocumentReview::class or TemplateReviewer::class.
     *
     * @return class-string<Model>
     */
    abstract protected function pendingReviewModelClass(): string;

    /**
     * Return the FK column that scopes pending review rows to this entity.
     * E.g. 'document_id' or 'template_id'.
     */
    abstract protected function pendingReviewForeignKey(): string;

    /** @return class-string<Model> */
    abstract protected function entityClass(): string;

    // ─── Unified implementations ──────────────────────────────────────────────

    /**
     * Ejecuta una operación dentro de transacción.
     */
    public function transaction(callable $callback): mixed
    {
        return DB::transaction($callback);
    }

    /**
     * Bloquea la entidad hasta el final de la transacción.
     *
     * Quien vaya a escribir en ella, en su cabezal, sus bloques, sus revisiones o sus
     * compartidos la bloquea ANTES de leer: el estado que compruebe ya no lo cambia otra
     * petición. Bloquear siempre esta fila, y la primera, evita además los interbloqueos.
     */
    public function lock(string $entityId): void
    {
        DB::table((new ($this->entityClass()))->getTable())->where('id', $entityId)->lockForUpdate()->value('id');
    }

    /**
     * Pone la fecha de modificación de la entidad: sus datos y sus bloques están en otras tablas,
     * y sin esto los listados por «última modificación» no notarían el cambio.
     */
    public function markAsModified(string $entityId): void
    {
        DB::table((new ($this->entityClass()))->getTable())->where('id', $entityId)->update(['updated_at' => now()]);
    }

    /**
     * Persiste el changelog de envío a validación en la versión de trabajo (head).
     */
    public function updateHeadVersionChangelog(string $entityId, string $changelog): void
    {
        $head = $this->findHead($entityId) ?? throw new RuntimeException('Entidad sin versión cabezal en entity_versions.');
        $head->changelog = $changelog;
        $head->save();
    }

    /**
     * Elimina el changelog de envío de la versión de trabajo (head).
     */
    public function clearHeadVersionChangelog(string $entityId): void
    {
        $this->findHead($entityId)?->fill(['changelog' => null])->save();
    }

    /**
     * Versión cabezal recién leída, sin el filtro de visibilidad del usuario: al publicar, el
     * validador puede haber dejado de ver la entidad que acaba de aprobar.
     */
    protected function findHead(string $entityId): ?EntityVersion
    {
        return EntityVersion::query()
            ->where('versionable_type', $this->entityClass())
            ->where('versionable_id', $entityId)
            ->where('version_number', 0)
            ->first();
    }

    /**
     * Etapa mínima entre revisiones con status pending para esta entidad, o null si no hay ninguna.
     */
    protected function minPendingReviewStage(string $entityId): ?int
    {
        /** @var class-string<Model> $modelClass */
        $modelClass = $this->pendingReviewModelClass();

        $min = $modelClass::query()
            ->where($this->pendingReviewForeignKey(), $entityId)
            ->where('status', 'pending')
            ->min('stage');

        return $min !== null ? (int) $min : null;
    }
}
