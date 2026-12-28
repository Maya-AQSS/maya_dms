<?php

declare(strict_types=1);

namespace App\Observers;

use App\Models\Theme;
use Illuminate\Database\Eloquent\Model;
use Maya\Messaging\Observers\AbstractAuditableModelObserver;

/**
 * Observer CRUD para {@see Theme}. Publica created/updated/deleted al
 * exchange `maya.audit` vía el patrón canónico
 * `AbstractAuditableModelObserver` shared.
 */
final class ThemeObserver extends AbstractAuditableModelObserver
{
    protected function auditEntityType(): string
    {
        return 'theme';
    }

    /** @return list<string> */
    protected function auditTemporalKeys(): array
    {
        return ['created_at', 'updated_at', 'deleted_at'];
    }

    protected function resolveAuditUserId(Model $model): string
    {
        return $this->resolvePanelActorUserId();
    }

    public function created(Theme $model): void
    {
        $this->auditAfterCreate('created', $model);
    }

    public function updated(Theme $model): void
    {
        $this->auditAfterUpdate('updated', $model);
    }

    public function deleted(Theme $model): void
    {
        $this->auditAfterDelete('deleted', $model);
    }
}
