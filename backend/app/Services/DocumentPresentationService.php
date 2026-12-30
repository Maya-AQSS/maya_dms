<?php

declare(strict_types=1);

namespace App\Services;

use App\DTOs\Versioning\WorkingRevisionConflictDto;
use App\Models\Document;
use App\Models\EntityVersion;
use App\Models\JwtUser;
use App\Policies\DocumentPolicy;
use App\Repositories\Contracts\CommentRepositoryInterface;
use App\Repositories\Contracts\DocumentRepositoryInterface;
use App\Repositories\Contracts\EntityVersionRepositoryInterface;
use App\Repositories\Contracts\UserDirectoryRepositoryInterface;
use App\Support\WorkingRevisionConflictResolver;
use Illuminate\Support\Collection;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * DMS-B07 cluster C / B04: decoración de presentación de documentos —
 * adjunta metadatos derivados (versión publicada, número de versión de plantilla,
 * revisor asignado, conflicto de revisión en curso) y resuelve qué versión recibe
 * cada usuario. Extraído de DocumentService (Document-específico,
 * enfoque 3b). DocumentService delega aquí (firma pública intacta).
 *
 * Nota arquitectónica (B04): estos métodos siguen "decorando" el modelo Eloquent
 * vía setAttribute, que es el patrón embebido de la casa (también para Templates).
 * Centralizarlos aquí los aísla del god-service; retirar el setAttribute por completo
 * (construir DocumentDerivedAttributes explícito en el punto de serialización) es el
 * siguiente paso, ya habilitado por DocumentDto::fromDerived.
 */
class DocumentPresentationService
{
    public function __construct(
        private readonly DocumentRepositoryInterface $documentRepository,
        private readonly EntityVersionRepositoryInterface $entityVersionRepository,
        private readonly UserDirectoryRepositoryInterface $userDirectoryRepository,
        private readonly CommentRepositoryInterface $commentRepository,
    ) {}

    public function attachLatestPublishedVersionMeta(Collection $documents): void
    {
        if ($documents->isEmpty()) {
            return;
        }

        $ids = $documents->pluck('id')->filter(fn ($id) => is_string($id) && $id !== '')->values()->all();
        if ($ids === []) {
            return;
        }

        $latestByDocument = $this->entityVersionRepository->findLatestPublishedRowsByVersionables(
            Document::class,
            $ids,
        );

        foreach ($documents as $document) {
            $meta = $latestByDocument[(string) $document->id] ?? null;
            $presentation = $document->presentation();
            $presentation->latestPublishedVersionId = $meta['id'] ?? null;
            $presentation->latestPublishedVersionNumber = $meta['version_number'] ?? null;
            $presentation->latestPublishedTitle = $meta !== null
                ? $this->extractPublishedTitleFromSnapshot($meta['snapshot_data'])
                : null;
        }
    }

    public function attachTemplateVersionNumbers(Collection $documents): void
    {
        if ($documents->isEmpty()) {
            return;
        }

        $versionIds = $documents
            ->pluck('template_version_id')
            ->filter(fn ($id) => is_string($id) && $id !== '')
            ->unique()
            ->values()
            ->all();
        if ($versionIds === []) {
            return;
        }

        $versionNumberById = $this->entityVersionRepository->findVersionNumbersByIds($versionIds);

        foreach ($documents as $document) {
            $templateVersionId = $document->template_version_id;
            if (! is_string($templateVersionId) || $templateVersionId === '') {
                continue;
            }
            if (array_key_exists($templateVersionId, $versionNumberById)) {
                $document->presentation()->templateVersionNumber = $versionNumberById[$templateVersionId];
            }
        }
    }

    public function attachIsAssignedReviewerMeta(Collection $documents, string $viewerId): void
    {
        if ($documents->isEmpty()) {
            return;
        }

        $ids = $documents->pluck('id')->filter(fn ($id) => is_string($id) && $id !== '')->values()->all();
        if ($ids === []) {
            return;
        }

        $assignedDocIds = array_flip(
            $this->documentRepository->findAssignedReviewerDocumentIds($ids, $viewerId),
        );

        foreach ($documents as $document) {
            $document->presentation()->isAssignedReviewer = array_key_exists((string) $document->id, $assignedDocIds);
        }
    }

    /**
     * Versión publicada que recibe el usuario en lugar de la copia de trabajo, o null si le
     * corresponde esta. Lo decide {@see DocumentPolicy::viewWorkingCopy()}.
     *
     * @throws NotFoundHttpException si solo puede ver lo publicado y no hay nada publicado.
     */
    public function publishedVersionServedTo(JwtUser $viewer, Document $document): ?EntityVersion
    {
        if ($viewer->can('viewWorkingCopy', $document)) {
            return null;
        }

        $published = $this->findLatestPublishedVersion((string) $document->id);
        // Sin snapshot legible no hay nada que servir: nunca se cae a la copia de trabajo.
        if (! is_array($published?->snapshot_data)) {
            throw new NotFoundHttpException;
        }

        return $published;
    }

    public function isAssignedReviewer(Document $document, string $viewerId): bool
    {
        return $document->status === 'in_review'
            && $this->documentRepository->isReviewerAssignedToDocument((string) $document->id, $viewerId);
    }

    /**
     * En un listado, quien no ve la copia de trabajo recibe los metadatos de la última
     * publicación, igual que en la ficha. Requiere los metadatos de compartición y de
     * revisor ya adjuntos.
     *
     * @param  Collection<int, Document>  $documents
     */
    public function overlayPublishedVersionForReaders(Collection $documents, JwtUser $viewer): void
    {
        $readers = $documents->reject(fn (Document $document): bool => $viewer->can('viewWorkingCopy', [
            $document,
            (bool) $document->presentation()->isSharedWithMe,
            (bool) $document->presentation()->isAssignedReviewer,
        ]));
        if ($readers->isEmpty()) {
            return;
        }

        $published = $this->entityVersionRepository->findLatestPublishedEntityVersionsByVersionableIds(
            Document::class,
            $readers->map(fn (Document $document): string => (string) $document->id)->values()->all(),
        );
        foreach ($readers as $document) {
            $version = $published->get((string) $document->id);
            if ($version !== null) {
                $document->setRelation('headVersion', $version);
            }
        }
    }

    /**
     * @param  array<string, mixed>|null  $snapshot  Ya decodificado por el cast
     *                                               `snapshot_data => array` de EntityVersion.
     */
    private function extractPublishedTitleFromSnapshot(?array $snapshot): ?string
    {
        if ($snapshot === null) {
            return null;
        }
        $title = data_get($snapshot, 'document.title');
        if (! is_string($title) || trim($title) === '') {
            return null;
        }

        return $title;
    }

    /**
     * Obtiene el nombre del usuario propietario del documento.
     * Devuelve un nombre por defecto si el usuario no existe.
     */
    public function getOwnerNameForDocument(string $documentId): string
    {
        $document = $this->documentRepository->findOrFailForRefreshAfterMutation($documentId);

        if ($document->owner_id === null) {
            return 'otro usuario';
        }

        $ownerName = $this->userDirectoryRepository->findNameById($document->owner_id);

        return $ownerName ?? 'otro usuario';
    }

    public function resolveWorkingRevisionConflict(Document $document): WorkingRevisionConflictDto
    {
        $this->documentRepository->loadHeadVersion($document);
        $this->documentRepository->loadOwner($document);
        $editorName = $document->owner?->name;
        if (($editorName === null || $editorName === '') && $document->owner_id !== null) {
            $editorName = $this->userDirectoryRepository->findNameById($document->owner_id);
        }

        return WorkingRevisionConflictResolver::resolve(
            (string) $document->status,
            $this->findLatestPublishedVersion($document->id),
            $document->headVersion,
            is_string($editorName) && $editorName !== '' ? $editorName : null,
        );
    }

    public function attachWorkingRevisionPresentationMeta(Document $document): void
    {
        WorkingRevisionConflictResolver::attachToModel(
            $document,
            $this->resolveWorkingRevisionConflict($document),
        );
    }

    /**
     * Prepara un documento para visualización, adjuntando relaciones y metadatos derivados.
     * Centraliza la carga de relaciones y cálculo de metadatos que antes estaban dispersos
     * en el controller.
     */
    public function prepareDocumentForDisplay(
        Document $document,
        ?EntityVersion $latestPublished = null,
        bool $isAssignedReviewer = false,
    ): void {
        // Cargar propietario si no está cargado
        $this->documentRepository->loadOwner($document);

        // Si se proporciona última versión publicada, establecerla como relación
        if ($latestPublished !== null) {
            $document->setRelation('headVersion', $latestPublished);
        }

        // Determinar si hay comentarios visibles para el usuario sobre este documento.
        $hasReviewComments = $this->commentRepository->existsForCommentable(
            Document::class,
            (string) $document->getKey(),
        );
        $document->setAttribute('has_review_comments', $hasReviewComments);

        // Establecer si es revisor asignado
        $document->presentation()->isAssignedReviewer = $isAssignedReviewer;
    }

    private function findLatestPublishedVersion(string $documentId): ?EntityVersion
    {
        return $this->entityVersionRepository->findLatestPublishedForEntity(Document::class, $documentId);
    }
}
