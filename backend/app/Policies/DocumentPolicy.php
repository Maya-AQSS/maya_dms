<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Document;
use App\Models\JwtUser;
use App\Services\Contracts\DocumentServiceInterface;
use App\Support\DocumentAcademicContextMatcher;
use App\Support\KnownAccess;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Autorización de documentos.
 *
 * El titular actual (owner tras delegación) puede enviar a revisión y editar.
 * `document.review` exige además fila en `document_reviews` (revisores definidos en la
 * plantilla y materializados al enviar a revisión; no hay asignación manual en documento).
 *
 * LISTADO Y DETALLE (catálogo):
 * - `document.index`: listar documentos; el global scope `user_access` aplica
 *   {@see Document::applyCatalogAccessFilter()} (publicados no personales cross-context).
 * - `document.show`: ver detalle; creador y titular no requieren este slug; revisores
 *   asignados en `in_review` tampoco. El resto usa el filtro de catálogo en {@see self::view()}.
 *
 * MUTACIONES (catálogo):
 * - `document.create`: crear programaciones (y anclar a plantilla visible).
 * - `document.update`: editar ajenos con slug; creador, titular o share `edit` sin slug.
 * - `document.delete`: borrar ajenos con slug; creador/titular el suyo sin slug.
 *   `update`/`delete` con slug exigen además {@see self::viewScoped()} (contexto académico):
 *   un compartido `read` deja ver el documento, pero no cuenta como ese contexto.
 *
 * Compartición ({@see self::share}): solo el titular actual gestiona filas en
 * `document_shares`.
 *
 * VERSIONADO Y HISTORIAL (catálogo):
 * - `document.version`: abrir ciclo de nueva versión sobre publicada (no titular);
 *   exige contexto académico ({@see DocumentAcademicContextMatcher}).
 * - `document.clone`: clonar publicada (no titular); además `document.update` o ser titular
 *   y contexto académico para no titulares.
 * - `document.history.view`: listar/ver snapshots publicados (`GET …/versions`).
 */
class DocumentPolicy
{
    public function __construct(
        private readonly DocumentServiceInterface $documentService,
    ) {}

    /**
     * Listar documentos: requiere `document.index`; el scope `user_access` aplica visibilidad de catálogo.
     */
    public function viewAny(JwtUser $user): bool
    {
        return $user->canReadAll() || $user->hasPermission('document.index');
    }

    /**
     * Ver detalle de un documento.
     *
     * Creador, titular y revisor asignado en `in_review` no requieren `document.show`.
     * El resto necesita `document.show` y visibilidad de catálogo
     * ({@see Document::applyCatalogAccessFilter()}).
     * `document.delete` no amplía la vista: solo autoriza borrar en {@see self::delete}.
     *
     * Los controladores que resuelven sin scope deben delegar aquí tras comprobar snapshot.
     */
    public function view(JwtUser $user, Document $document): bool
    {
        return $user->canReadAll()
            || isset($this->visibleIds($user, collect([$document]))[(string) $document->getKey()]);
    }

    /**
     * Los documentos del lote que puede ver el usuario, por id, sin contar `dms.admin.read`.
     *
     * @param  Collection<int, Document>  $documents
     * @return array<string, true>
     */
    private function visibleIds(JwtUser $user, Collection $documents): array
    {
        $userId = (string) $user->getAuthIdentifier();
        $key = static fn (Document $document): string => (string) $document->getKey();
        [$own, $others] = $documents->partition(fn (Document $document): bool => $this->isTitular($user, $document));
        $visible = $own->map($key)->all();
        $others = $others->filter(static fn (Document $document): bool => $key($document) !== '');

        $inReview = $others->where('status', 'in_review')->map($key)->values()->all();
        if ($inReview !== []) {
            array_push($visible, ...DB::table('document_reviews')
                ->whereIn('document_id', $inReview)
                ->where('reviewer_id', $userId)
                ->pluck('document_id'));
        }

        $pending = array_values(array_diff($others->map($key)->all(), $visible));
        if ($pending !== [] && $user->hasPermission('document.show')) {
            array_push($visible, ...Document::query()
                ->withoutGlobalScope('user_access')
                ->where(fn ($q) => Document::applyCatalogAccessFilter($q, $userId))
                ->whereKey($pending)
                ->pluck('documents.id'));
        }

        return array_fill_keys($visible, true);
    }

    /**
     * Para un listado: lo que piden {@see self::clone()}, {@see self::viewHistory()} y
     * {@see self::attemptStartRevision()}, en unas pocas consultas para todas las filas.
     * Requiere los metadatos de la última publicación ya adjuntos.
     *
     * @param  Collection<int, Document>  $documents
     * @return array<string, KnownAccess> Por id de documento.
     */
    public function knownAccess(JwtUser $user, Collection $documents): array
    {
        $visible = $user->canReadAll() ? null : $this->visibleIds($user, $documents);
        $inContext = DocumentAcademicContextMatcher::matchingIds($user, $documents);

        return $documents->mapWithKeys(static fn (Document $document): array => [
            (string) $document->getKey() => new KnownAccess(
                isVisible: $visible === null || isset($visible[(string) $document->getKey()]),
                isPublished: $document->presentation()->latestPublishedVersionId !== null,
                isInAcademicContext: isset($inContext[(string) $document->getKey()]),
            ),
        ])->all();
    }

    /**
     * Decide si quien puede ver el documento recibe la copia de trabajo (borrador, en
     * revisión o rechazada) o solo la última versión publicada. Vale para todas las
     * salidas: ficha, listado, bloques, vista previa, PDF, DOCX, migración y revisiones.
     *
     * La ven el titular, el admin de solo lectura, los usuarios con quienes se comparte y
     * los revisores mientras está en revisión. No sustituye a {@see self::view()}.
     *
     * @param  bool|null  $isShared  Si ya se sabe (listados): evita una consulta por documento.
     * @param  bool|null  $isReviewer  Ídem.
     */
    public function viewWorkingCopy(JwtUser $user, Document $document, ?bool $isShared = null, ?bool $isReviewer = null): bool
    {
        if (! in_array($document->status, ['draft', 'in_review', 'rejected'], true)
            || $user->canReadAll()
            || $this->isTitular($user, $document)) {
            return true;
        }

        $userId = (string) $user->getAuthIdentifier();
        if ($isShared ?? $document->shares()->where('user_id', $userId)->exists()) {
            return true;
        }

        return $document->status === 'in_review'
            && ($isReviewer ?? $document->reviews()->where('reviewer_id', $userId)->exists());
    }

    /**
     * Visibilidad ACOTADA real, sin el atajo de admin-lectura.
     *
     * Es la precondición de visibilidad de las acciones de ESCRITURA. Reaplica el filtro
     * `user_access` real ignorando el bypass de admin-lectura, garantizando que
     * `dms.admin.read` no pueda autorizar nunca una mutación sobre documentos ajenos.
     */
    private function viewScoped(JwtUser $user, Document $document): bool
    {
        $userId = (string) $user->getAuthIdentifier();

        if ($this->isTitular($user, $document)) {
            return true;
        }

        $documentId = $document->getKey();
        if ($documentId === null || $documentId === '') {
            return true;
        }

        if ($document->status === 'in_review'
            && DB::table('document_reviews')
                ->where('document_id', $documentId)
                ->where('reviewer_id', $userId)
                ->exists()) {
            return true;
        }

        if (! $user->hasPermission('document.show')) {
            return false;
        }

        // Escritura: compartidos para editar y publicados con solapamiento académico. Reaplica el filtro
        // acotado con el scope global desactivado para que el bypass de admin-lectura no
        // amplíe la visibilidad de mutación.
        return Document::query()
            ->withoutGlobalScope('user_access')
            ->where(fn ($q) => Document::applyUserAccessFilter($q, $userId))
            ->whereKey($documentId)
            ->exists();
    }

    /**
     * Crear documentos / programaciones.
     */
    public function create(JwtUser $user): bool
    {
        return $user->hasPermission('document.create');
    }

    /**
     * Editar metadatos, bloques u otras mutaciones de contenido del documento.
     */
    public function update(JwtUser $user, Document $document): bool
    {
        if (! in_array($document->status, ['draft', 'rejected'], true)) {
            return false;
        }

        $userId = (string) $user->getAuthIdentifier();

        if ($this->isTitular($user, $document)) {
            return true;
        }

        if ($this->hasEditShare($document, $userId)) {
            return true;
        }

        if (! $user->hasPermission('document.update')) {
            return false;
        }

        return $this->viewScoped($user, $document);
    }

    /**
     * Alta o modificación de compartidos del documento (POST shares).
     */
    public function share(JwtUser $user, Document $document): bool
    {
        return $user->getAuthIdentifier() === $document->owner_id;
    }

    public function hasEditShareForUser(JwtUser $user, Document $document): bool
    {
        return $this->hasEditShare($document, (string) $user->getAuthIdentifier());
    }

    private function hasEditShare(Document $document, string $userId): bool
    {
        if ($document->relationLoaded('shares')) {
            return $document->shares->contains(
                fn ($share) => (string) $share->user_id === $userId && $share->permission === 'edit',
            );
        }

        if ($document->getKey() === null) {
            return false;
        }

        return $document->shares()
            ->where('user_id', $userId)
            ->where('permission', 'edit')
            ->exists();
    }

    /**
     * Eliminar u operaciones de baja del documento.
     *
     * El titular o creador puede borrar el suyo sin `document.delete`.
     * Con slug global hace falta además poder ver el documento (scope académico).
     */
    public function delete(JwtUser $user, Document $document): bool
    {
        if ($this->isTitular($user, $document)) {
            return true;
        }

        if (! $user->hasPermission('document.delete')) {
            return false;
        }

        return $this->viewScoped($user, $document);
    }

    /**
     * Publicación explícita del documento: solo el titular.
     * La ausencia de revisiones pendientes se verifica en DocumentService::publishDocument,
     * no aquí; esta policy únicamente controla quién tiene permiso para invocar el endpoint.
     */
    public function publish(JwtUser $user, Document $document): bool
    {
        return $user->getAuthIdentifier() === $document->owner_id;
    }

    /**
     * Revisión / aprobación / rechazo del documento en flujo de revisión.
     *
     * Requiere `document.review` y estar en `document_reviews` (pool de la plantilla).
     * El servicio verifica además etapa, estado pendiente y modo secuencial/paralelo.
     */
    public function review(JwtUser $user, Document $document): bool
    {
        if (! $user->hasPermission('document.review')) {
            return false;
        }

        return $document->reviews()
            ->where('reviewer_id', (string) $user->getAuthIdentifier())
            ->exists();
    }

    /**
     * Crear/listar comentarios en bloques de documento (`comment-block.create` + titular/creador o revisor).
     */
    public function comment(JwtUser $user, Document $document): bool
    {
        if (! $user->hasPermission('comment-block.create')) {
            return false;
        }

        return app(CommentPolicy::class)->mayParticipateOnDocument($user, $document);
    }

    /**
     * Delegación de titularidad a otro usuario: solo el titular actual.
     */
    public function delegate(JwtUser $user, Document $document): bool
    {
        return $user->getAuthIdentifier() === $document->owner_id;
    }

    /**
     * Envío a revisión (p. ej. transición draft → in_review): solo el titular actual.
     */
    public function submit(JwtUser $user, Document $document): bool
    {
        return $user->getAuthIdentifier() === $document->owner_id;
    }

    /**
     * Clonar documento publicado en un expediente nuevo.
     *
     * Requiere visibilidad de catálogo ({@see self::view()}), snapshot publicado,
     * `document.create` y (titular o `document.clone` + `document.update`).
     * No titular: además contexto académico del perfil ({@see DocumentAcademicContextMatcher}).
     */
    public function clone(JwtUser $user, Document $document, ?KnownAccess $known = null): bool
    {
        if ($user->canReadAll()) {
            return false;
        }

        if (! ($known?->isVisible ?? $this->view($user, $document))) {
            return false;
        }

        $documentId = (string) $document->getKey();
        if ($documentId === '') {
            return false;
        }

        if (! ($known?->isPublished ?? $this->documentService->hasPublishedSnapshot($documentId))) {
            return false;
        }

        if (! $user->hasPermission('document.create')) {
            return false;
        }

        if ($this->isTitular($user, $document)) {
            return true;
        }

        if (! ($known?->isInAcademicContext ?? DocumentAcademicContextMatcher::matches($user, $document))) {
            return false;
        }

        if (! $user->hasPermission('document.clone')) {
            return false;
        }

        return $user->hasPermission('document.update');
    }

    /**
     * Descarta la versión de trabajo (draft/in_review) y restaura la última publicación.
     * Solo el creador, el titular o quien tenga `document.update` puede descartar.
     */
    public function discard(JwtUser $user, Document $document): bool
    {
        if (! in_array($document->status, ['draft', 'in_review', 'rejected'], true)) {
            return false;
        }

        return $this->isTitular($user, $document);
    }

    /**
     * Ver historial de versiones publicadas ({@see DocumentVersionController}).
     */
    public function viewHistory(JwtUser $user, Document $document, ?KnownAccess $known = null): bool
    {
        // Lectura: el admin de solo lectura ve el historial completo.
        if ($user->canReadAll()) {
            return true;
        }

        if (! ($known?->isVisible ?? $this->view($user, $document))) {
            return false;
        }

        if ($this->isTitular($user, $document)) {
            return true;
        }

        return $user->hasPermission('document.history.view');
    }

    /**
     * Puede solicitar una nueva versión (permiso de entrada al endpoint).
     * La disponibilidad concreta (p. ej. borrador en curso) la resuelve el controller con 409.
     *
     * Titular sin slug; no titular exige `document.version` y contexto académico.
     */
    public function attemptStartRevision(JwtUser $user, Document $document, ?KnownAccess $known = null): bool
    {
        if ($user->canReadAll()) {
            return false;
        }

        if (! ($known?->isVisible ?? $this->view($user, $document))) {
            return false;
        }

        if ($this->isTitular($user, $document)) {
            return true;
        }

        if (! $user->hasPermission('document.version')) {
            return false;
        }

        return $known?->isInAcademicContext ?? DocumentAcademicContextMatcher::matches($user, $document);
    }

    /**
     * Publicado → borrador para preparar una nueva versión publicada del mismo expediente.
     *
     * Titular o permiso `document.version`, siempre que pueda ver el documento.
     */
    public function startRevision(JwtUser $user, Document $document): bool
    {
        if ($document->status !== 'published') {
            return false;
        }

        return $this->attemptStartRevision($user, $document);
    }

    /**
     * Titular efectivo del documento.
     *
     * Si existe un titular operativo (`owner_id`), solo ese usuario lo es. El autor
     * (`created_by`) conserva la titularidad únicamente mientras no exista un titular
     * distinto; tras una cesión deja de tener acceso por autoría (queda solo como atribución).
     */
    private function isTitular(JwtUser $user, Document $document): bool
    {
        $userId = (string) $user->getAuthIdentifier();
        $ownerId = (string) $document->owner_id;

        if ($ownerId !== '') {
            return $userId === $ownerId;
        }

        return $userId === (string) $document->created_by;
    }
}
