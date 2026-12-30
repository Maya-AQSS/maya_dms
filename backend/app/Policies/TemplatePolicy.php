<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\TemplateVisibilityLevel;
use App\Models\JwtUser;
use App\Models\Template;
use App\Services\Contracts\TemplateServiceInterface;
use App\Services\TemplatePublishingService;
use App\Support\DocumentHeadSnapshot;
use App\Support\KnownAccess;
use App\Support\TemplateHeadSnapshot;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Autorización sobre plantillas normativas.
 *
 * REGLAS DE EDICIÓN:
 * - En borrador (`draft`): solo el creador puede editar.
 * - En publicada (`published`): puede editar el creador o quien tenga `template.update`,
 *   siempre que además pueda ver la plantilla (scope/contexto académico + `template.show`).
 *
 * LISTADO Y DETALLE (catálogo):
 * - `template.index`: listar plantillas (global, personal, equipo, contexto académico).
 * - `template.show`: ver detalle; el creador y los revisores asignados no requieren este slug.
 *
 * MUTACIONES (catálogo):
 * - `template.create`: crear visibilidad compartida; personal sin slug (cualquier usuario autenticado).
 * - `template.update`: editar publicada si no es creador; borrador/rechazado solo creador.
 * - `template.delete`: borrar ajenas; el creador siempre puede borrar la suya.
 * - `template.review`: aprobar/rechazar; además debe figurar en `template_reviewers`.
 * - `template.assign-review`: asignar revisores en plantillas no personales; en personal solo el creador en borrador/rechazado.
 * - `template.version`: abrir ciclo de nueva versión sobre publicada (no creador).
 * - `template.clone`: clonar publicada (no creador); ser creador del origen exime de este slug.
 * - `template.history.view`: listar/ver snapshots publicados (no creador).
 * - La visibilidad no personal (compartida) exige además `template.create`.
 *
 * REGLAS DE BORRADO:
 * - El creador puede borrar su propia plantilla.
 * - Cualquier usuario con `template.delete` puede borrar cualquier plantilla.
 *
 * REGLAS DE REVISIÓN:
 * - Solo usuarios con permiso `template.review` y asignados en `template_reviewers`
 *   pueden aprobar/rechazar.
 * - El creador puede autoasignarse como revisor si tiene `template.review`; en ese
 *   caso su aprobación cuenta igual que la de cualquier otro revisor.
 *
 * REGLAS DE PUBLICACIÓN:
 * - Una compartida tiene siempre al menos un revisor, que puede ser el creador
 *   ({@see TemplatePublishingService::assertSharedTemplateHasReviewers()}).
 * - Personal sin revisores: el creador publica directamente desde `draft` (vía submit-review o /publish).
 * - Con revisores: la publicación es automática al aprobar el último revisor (approveReview).
 *   El endpoint /publish también está disponible para revisores desde `in_review`, pero solo
 *   publica si todos han aprobado: no sustituye a la aprobación de nadie.
 * - El rechazo devuelve la plantilla a `draft`; el resto de revisores ya no necesita actuar.
 *
 * Uso en controladores:
 *   $this->authorize('create', [Template::class, $visibilityLevelString]);
 *   $this->authorize('update', [$template, $targetVisibilityLevelString]);
 */
class TemplatePolicy
{
    public function __construct(
        private readonly TemplateServiceInterface $templateService,
    ) {}

    /**
     * Listar plantillas: requiere `template.index`; el global scope acota filas visibles.
     */
    public function viewAny(JwtUser $user): bool
    {
        return $user->canReadAll() || $user->hasPermission('template.index');
    }

    /**
     * Ver una plantilla: scope académico (o revisor asignado / creador); además `template.show` o
     * `document.create` para previsualizar en creación de programaciones.
     * `template.delete` no amplía la vista: solo autoriza borrar en {@see self::delete}.
     *
     * Los controladores que resuelven la plantilla sin el scope `user_access` deben delegar aquí.
     */
    public function view(JwtUser $user, Template $template): bool
    {
        // Admin de SOLO LECTURA: ve cualquier plantilla. Atajo exclusivo de lectura;
        // las acciones de escritura usan viewScoped() (sin este atajo).
        if ($user->canReadAll()) {
            return true;
        }

        return $this->viewScoped($user, $template);
    }

    /**
     * Decide si quien puede ver la plantilla recibe la copia de trabajo (borrador, en
     * revisión o rechazada) o solo la última versión publicada. Vale para todas las
     * salidas: ficha, listado, bloques, vista previa y PDF.
     *
     * La ven el creador, el admin de solo lectura y los revisores mientras está en
     * revisión. No sustituye a {@see self::view()}.
     *
     * @param  bool|null  $isReviewer  Si ya se sabe (listados): evita una consulta por plantilla.
     */
    public function viewWorkingCopy(JwtUser $user, Template $template, ?bool $isReviewer = null): bool
    {
        if (! in_array($template->status, ['draft', 'in_review', 'rejected'], true)
            || $user->canReadAll()
            || (string) $template->created_by === (string) $user->getAuthIdentifier()) {
            return true;
        }

        return $template->status === 'in_review'
            && ($isReviewer ?? $template->reviewers()->where('user_id', (string) $user->getAuthIdentifier())->exists());
    }

    /**
     * Visibilidad ACOTADA real, sin el atajo de admin-lectura.
     *
     * Precondición de visibilidad de las acciones de ESCRITURA: reaplica el filtro
     * `user_access` real ignorando el bypass de admin-lectura, de modo que
     * `dms.admin.read` no pueda autorizar nunca una mutación sobre plantillas ajenas.
     */
    private function viewScoped(JwtUser $user, Template $template): bool
    {
        $templateId = $template->getKey();
        // Un modelo sin ID es una instancia transitoria (no persistida). En ese caso no hay
        // datos que proteger, por lo que se permite la vista si el permiso está presente.
        // En producción los controladores siempre pasan un modelo recuperado de BD.
        if ($templateId === null || $templateId === '') {
            return (string) $template->created_by === (string) $user->getAuthIdentifier()
                || $user->hasPermission('template.show')
                || $user->hasPermission('document.create');
        }

        return isset($this->idsInScope($user, collect([$template]))[(string) $templateId]);
    }

    /**
     * Las plantillas del lote que entran en el ámbito real del usuario, por id.
     *
     * @param  Collection<int, Template>  $templates
     * @return array<string, true>
     */
    private function idsInScope(JwtUser $user, Collection $templates): array
    {
        $userId = (string) $user->getAuthIdentifier();
        $inScope = [];
        $pending = [];
        foreach ($templates as $template) {
            if ((string) $template->created_by === $userId) {
                $inScope[(string) $template->getKey()] = true;
            } else {
                $pending[(string) $template->getKey()] = true;
            }
        }
        // Cada regla se consulta una vez, y solo por las que aún no entran.
        $apply = function (callable $findIds) use (&$inScope, &$pending): void {
            if ($pending === []) {
                return;
            }
            foreach ($findIds(array_keys($pending)) as $id) {
                $inScope[(string) $id] = true;
                unset($pending[(string) $id]);
            }
        };

        // Creador original que cedió la plantilla: accede si hay al menos un snapshot
        // publicado inmutable donde él era el created_by.
        $apply(fn (array $ids) => DB::table('entity_versions')
            ->where('versionable_type', Template::class)
            ->whereIn('versionable_id', $ids)
            ->where('version_number', '>', 0)
            ->where('is_snapshot_immutable', true)
            ->whereRaw(TemplateHeadSnapshot::jsonTemplateFieldExpression('entity_versions', 'created_by').' = ?', [$userId])
            ->distinct()
            ->pluck('versionable_id'));

        // Revisor asignado: puede ver siempre, independientemente de permisos genéricos.
        // Esto cubre también el caso borrador donde el scope user_access no incluye al revisor.
        $apply(fn (array $ids) => DB::table('template_reviewers')
            ->whereIn('template_id', $ids)
            ->where('user_id', $userId)
            ->pluck('template_id'));

        if (! $user->hasPermission('template.show') && ! $user->hasPermission('document.create')) {
            return $inScope;
        }

        // Catálogo visible (scope user_access): incluye compartidas con snapshot publicado aunque el
        // cabezal esté en borrador; excluye plantillas personales ajenas. Se reaplica el filtro real
        // con el scope global desactivado para que el bypass de admin-lectura no amplíe la escritura.
        $apply(fn (array $ids) => Template::query()
            ->withoutGlobalScope('user_access')
            ->where(fn ($q) => Template::applyUserAccessFilter($q, $userId))
            ->whereKey($ids)
            ->pluck('templates.id'));

        // Fuera del listado del scope: p. ej. anclada solo vía documento; requiere leer plantillas.
        if ($user->hasPermission('template.show')) {
            $apply(fn (array $ids): array => array_filter($ids, fn (string $id): bool => $this->mayViewTemplateAnchoredOnAccessibleDocument($user, $id)));
        }

        return $inScope;
    }

    /**
     * Para un listado: lo que piden {@see self::clone()}, {@see self::viewHistory()} y
     * {@see self::attemptStartRevision()}, en unas pocas consultas para todas las filas.
     * Requiere los metadatos de la última publicación ya adjuntos.
     *
     * @param  Collection<int, Template>  $templates
     * @return array<string, KnownAccess> Por id de plantilla.
     */
    public function knownAccess(JwtUser $user, Collection $templates): array
    {
        $inScope = $this->idsInScope($user, $templates);

        return $templates->mapWithKeys(fn (Template $template): array => [
            (string) $template->getKey() => new KnownAccess(
                isVisible: isset($inScope[(string) $template->getKey()]),
                isPublished: $template->presentation()->latestPublishedVersionId !== null,
            ),
        ])->all();
    }

    /**
     * Usuario con relación a un documento no borrado que usa esta plantilla (titular, creador, compartido o revisor).
     */
    private function mayViewTemplateAnchoredOnAccessibleDocument(JwtUser $user, string $templateId): bool
    {
        $userId = (string) $user->getAuthIdentifier();
        if ($userId === '') {
            return false;
        }

        return DB::table('documents')
            ->join('entity_versions as document_head_ev', 'document_head_ev.id', '=', 'documents.head_entity_version_id')
            ->where('documents.template_id', $templateId)
            ->whereNull('documents.deleted_at')
            ->where(function ($outer) use ($userId) {
                $outer->whereRaw(DocumentHeadSnapshot::jsonDocumentFieldExpression('document_head_ev', 'owner_id').' = ?', [$userId])
                    ->orWhereRaw(DocumentHeadSnapshot::jsonDocumentFieldExpression('document_head_ev', 'created_by').' = ?', [$userId])
                    ->orWhereExists(function ($sub) use ($userId) {
                        $sub->select(DB::raw(1))
                            ->from('document_reviews')
                            ->whereColumn('document_reviews.document_id', 'documents.id')
                            ->where('document_reviews.reviewer_id', $userId);
                    })
                    ->orWhereExists(function ($sub) use ($userId) {
                        $sub->select(DB::raw(1))
                            ->from('document_shares')
                            ->whereColumn('document_shares.document_id', 'documents.id')
                            ->where('document_shares.user_id', $userId);
                    });
            })
            ->exists();
    }

    /**
     * Crear plantilla.
     *
     * Visibilidad personal: cualquier usuario autenticado.
     * Visibilidad compartida: requiere `template.create`.
     *
     * @param  string|null  $visibilityLevel  Valor de {@see TemplateVisibilityLevel}.
     */
    public function create(JwtUser $user, ?string $visibilityLevel = null): bool
    {
        $level = $this->normalizeVisibility($visibilityLevel);

        if ($level === TemplateVisibilityLevel::Personal) {
            return true;
        }

        return $user->hasPermission('template.create');
    }

    /**
     * Editar una plantilla.
     *
     * Solo el creador puede editar, y únicamente cuando la plantilla está en borrador.
     * Si se cambia la visibilidad a no personal, aplica además la regla de {@see self::create}.
     *
     * @param  string|null  $targetVisibilityLevel  Nivel de visibilidad pretendido, si viene en el body.
     */
    public function update(JwtUser $user, Template $template, ?string $targetVisibilityLevel = null): bool
    {
        $isCreator = (string) $user->getAuthIdentifier() === (string) $template->created_by;

        if (in_array($template->status, ['draft', 'rejected'], true)) {
            if (! $isCreator) {
                return false;
            }
            if ($targetVisibilityLevel !== null) {
                return $this->create($user, $targetVisibilityLevel);
            }

            return true;
        }

        if ($template->status !== 'published') {
            return false;
        }

        if (! $this->viewScoped($user, $template)) {
            return false;
        }

        if (! $isCreator && ! $user->hasPermission('template.update')) {
            return false;
        }

        if ($targetVisibilityLevel !== null) {
            return $this->create($user, $targetVisibilityLevel);
        }

        return true;
    }

    /**
     * Transferencia de propiedad de una plantilla (cambio de `created_by`).
     *
     * - Transferencia pura (sin otros campos): el creador actual o un admin con
     *   `template.transfer-ownership`.
     * - Transferencia mezclada con otra actualización: solo el creador actual
     *   (que además debe poder actualizar la plantilla por las reglas de {@see self::update}).
     *
     * @param  bool  $pure  true si el único campo que cambia es `created_by`.
     */
    public function transferOwnership(JwtUser $user, Template $template, bool $pure = true): bool
    {
        $isCreator = (string) $user->getAuthIdentifier() === (string) $template->created_by;

        if ($pure) {
            return $isCreator || $user->hasPermission('template.transfer-ownership');
        }

        // Transferencia mezclada con otra edición: solo el creador actual.
        return $isCreator;
    }

    /**
     * Eliminar o archivar plantilla.
     *
     * El creador puede borrar su propia plantilla.
     * Cualquier usuario con `template.delete` puede borrar cualquier plantilla (borrado global,
     * comportamiento intencionado del slug destructivo).
     *
     * Excepción: el bypass de admin-lectura (`dms.admin.read`) NO debe ampliar el alcance de
     * borrado. Un admin de lectura que además tenga `template.delete` solo puede borrar dentro
     * de su ámbito real ({@see self::viewScoped()}), nunca plantillas personales ajenas que
     * solo ve gracias a la visibilidad total de lectura.
     */
    public function delete(JwtUser $user, Template $template): bool
    {
        if ((string) $user->getAuthIdentifier() === (string) $template->created_by) {
            return true;
        }

        if (! $user->hasPermission('template.delete')) {
            return false;
        }

        if ($user->canReadAll()) {
            return $this->viewScoped($user, $template);
        }

        return true;
    }

    /**
     * Clonar plantilla publicada en un borrador nuevo.
     *
     * Requiere poder ver el origen, `template.create` en la visibilidad del clon,
     * y (creador del origen o `template.clone`).
     */
    public function clone(JwtUser $user, Template $template, ?KnownAccess $known = null): bool
    {
        if (! ($known?->isVisible ?? $this->viewScoped($user, $template))) {
            return false;
        }

        $templateId = (string) $template->getKey();
        if ($templateId === '') {
            return false;
        }

        if (! ($known?->isPublished ?? $this->templateService->hasPublishedSnapshot($templateId))) {
            return false;
        }

        $visibility = $template->visibility_level instanceof TemplateVisibilityLevel
            ? $template->visibility_level->value
            : (string) $template->visibility_level;

        if (! $this->create($user, $visibility)) {
            return false;
        }

        $isCreator = (string) $user->getAuthIdentifier() === (string) $template->created_by;

        if ($isCreator) {
            return true;
        }

        // Quien no es creador del origen necesita `template.clone`.
        // Clonar crea un borrador nuevo del clonador, no modifica el origen,
        // por lo que exigir `template.update` es desproporcionado.
        return $user->hasPermission('template.clone');
    }

    /**
     * Ver historial de versiones publicadas (`GET …/versions`, `GET …/template-versions/{id}`).
     */
    public function viewHistory(JwtUser $user, Template $template, ?KnownAccess $known = null): bool
    {
        // Lectura: el admin de solo lectura ve el historial completo.
        if ($user->canReadAll()) {
            return true;
        }

        if (! ($known?->isVisible ?? $this->view($user, $template))) {
            return false;
        }

        if ((string) $user->getAuthIdentifier() === (string) $template->created_by) {
            return true;
        }

        return $user->hasPermission('template.history.view');
    }

    /**
     * Descarta la versión de trabajo (draft/in_review/rejected) y restaura la última publicación.
     * Solo el creador puede descartar — ni revisores ni usuarios con permisos globales.
     */
    public function discard(JwtUser $user, Template $template): bool
    {
        if (! in_array($template->status, ['draft', 'in_review', 'rejected'], true)) {
            return false;
        }

        return (string) $user->getAuthIdentifier() === (string) $template->created_by;
    }

    /**
     * Puede solicitar una nueva versión (permiso de entrada al endpoint).
     * La disponibilidad concreta (p. ej. borrador en curso) la resuelve el controller con 409.
     */
    public function attemptStartRevision(JwtUser $user, Template $template, ?KnownAccess $known = null): bool
    {
        // Acción de escritura (abre un ciclo de nueva versión): usa la visibilidad acotada,
        // de modo que `dms.admin.read` no habilite iniciar revisiones de plantillas ajenas.
        if (! ($known?->isVisible ?? $this->viewScoped($user, $template))) {
            return false;
        }

        $isCreator = (string) $user->getAuthIdentifier() === (string) $template->created_by;

        return $isCreator || $user->hasPermission('template.version');
    }

    /**
     * Publicada → borrador para preparar una nueva versión (misma plantilla).
     *
     * Creador o permiso `template.version`, siempre que pueda ver la plantilla.
     */
    public function startRevision(JwtUser $user, Template $template): bool
    {
        if ($template->status !== 'published') {
            return false;
        }

        return $this->attemptStartRevision($user, $template);
    }

    /**
     * Asignar revisores de plantilla (POST …/reviewers).
     *
     * Personal: solo el creador en borrador o rechazado.
     * Resto de visibilidades: `template.assign-review`.
     */
    public function assignReview(JwtUser $user, Template $template): bool
    {
        if (! in_array($template->status, ['draft', 'rejected'], true)) {
            return false;
        }

        $level = $this->normalizeVisibility(
            $template->visibility_level instanceof TemplateVisibilityLevel
                ? $template->visibility_level->value
                : (string) $template->visibility_level,
        );

        if ($level === TemplateVisibilityLevel::Personal) {
            return (string) $user->getAuthIdentifier() === (string) $template->created_by;
        }

        return $user->hasPermission('template.assign-review');
    }

    /**
     * Revisión / aprobación.
     *
     * Requiere permiso `template.review` y estar asignado en `template_reviewers`.
     */
    public function review(JwtUser $user, Template $template): bool
    {
        if (! $user->hasPermission('template.review')) {
            return false;
        }

        $userId = $user->getAuthIdentifier();

        return $template->reviewers()
            ->where('user_id', $userId)
            ->exists();
    }

    /**
     * Crear/listar comentarios en bloques de plantilla (`comment-block.create` + creador o revisor).
     */
    public function comment(JwtUser $user, Template $template): bool
    {
        if (! $user->hasPermission('comment-block.create')) {
            return false;
        }

        return app(CommentPolicy::class)->mayParticipateOnTemplate($user, $template);
    }

    /**
     * Publicación explícita de plantilla.
     *
     * - Sin revisores: el creador. Si es compartida, el servicio responde 422 con lo que le
     *   falta; un 403 aquí no lo explicaría.
     * - Con revisores: solo uno de ellos, desde `in_review`.
     *   (La publicación automática al último approval se gestiona en approveReview.)
     */
    public function publish(JwtUser $user, Template $template): bool
    {
        if ((string) $user->getAuthIdentifier() === (string) $template->created_by) {
            return in_array($template->status, ['draft', 'in_review'], true)
                && $template->reviewers()->doesntExist();
        }

        return $template->status === 'in_review' && $this->review($user, $template);
    }

    /**
     * Enviar borrador a revisión: solo el creador y únicamente desde `draft`.
     *
     * La guardia de estado aquí es redundante con {@see TemplateReviewService::submitForReview}
     * pero evita que UI o código externo traten `can('submitForReview', $template)` como `true`
     * para plantillas ya en revisión o publicadas.
     */
    public function submitForReview(JwtUser $user, Template $template): bool
    {
        return (string) $user->getAuthIdentifier() === (string) $template->created_by
            && in_array($template->status, ['draft', 'rejected'], true);
    }

    /**
     * Normaliza el nivel de visibilidad a un valor de {@see TemplateVisibilityLevel}.
     */
    private function normalizeVisibility(?string $visibilityLevel): TemplateVisibilityLevel
    {
        if ($visibilityLevel === null || $visibilityLevel === '') {
            return TemplateVisibilityLevel::Personal;
        }

        return TemplateVisibilityLevel::tryFrom($visibilityLevel)
            ?? TemplateVisibilityLevel::Personal;
    }
}
