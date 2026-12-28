<?php

declare(strict_types=1);

namespace App\Services;

use App\DTOs\Documents\ApplyTemplateMigrationDto;
use App\DTOs\Documents\BlockDisplayDto;
use App\DTOs\Documents\BlockUpdateDto;
use App\DTOs\Documents\CreateDocumentDto;
use App\DTOs\Documents\CreateDocumentSnapshotDto;
use App\DTOs\Documents\CreationOptionDto;
use App\DTOs\Documents\DeleteDocumentBlockDto;
use App\DTOs\Documents\DocumentDto;
use App\DTOs\Documents\DocumentFilterDto;
use App\DTOs\Documents\DocumentMigrationPayloadDto;
use App\DTOs\Documents\DocumentReviewDto;
use App\DTOs\Documents\DocumentShareResultDto;
use App\DTOs\Documents\ReviewerPoolDto;
use App\DTOs\Documents\TemplateVersionStatusDto;
use App\DTOs\Documents\UpdateDocumentBlockDto;
use App\DTOs\Users\JwtProfileDto;
use App\DTOs\Versioning\DocumentVersionDetailDto;
use App\DTOs\Versioning\DocumentVersionDto;
use App\DTOs\Versioning\DocumentVersionSummaryDto;
use App\DTOs\Versioning\WorkingRevisionConflictDto;
use App\Enums\TemplateVisibilityLevel;
use App\Events\DocumentSubmittedForReview;
use App\Events\OwnershipTransferred;
use App\Models\Document;
use App\Models\DocumentBlock;
use App\Models\DocumentVersion;
use App\Models\EntityVersion;
use App\Models\JwtUser;
use App\Models\Template;
use App\Repositories\Contracts\AcademicHierarchyRepositoryInterface;
use App\Repositories\Contracts\CommentRepositoryInterface;
use App\Repositories\Contracts\DocumentBlockRepositoryInterface;
use App\Repositories\Contracts\DocumentRepositoryInterface;
use App\Repositories\Contracts\EntityVersionRepositoryInterface;
use App\Repositories\Contracts\TeamReadRepositoryInterface;
use App\Repositories\Contracts\TemplateRepositoryInterface;
use App\Repositories\Contracts\UserDirectoryRepositoryInterface;
use App\Services\Concerns\NotifiesOwner;
use App\Services\Contracts\DocumentServiceInterface;
use App\Services\Contracts\SnapshotServiceInterface;
use App\Support\AcademicScopeContext;
use App\Support\AcademicScopeNormalizer;
use App\Support\CloneDeadlinePolicy;
use App\Support\DocumentAcademicListFilterResolver;
use App\Support\DocumentReviewModeResolver;
use App\Support\ReviewValidationNotificationRecipients;
use App\Support\TemplateHeadSnapshot;
use App\Support\VersionSubmissionChangelog;
use App\Support\VersionSubmissionCycles;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Maya\Http\Pagination\PaginatedDto;
use Maya\Messaging\Publishers\NotificationPublisher;

class DocumentService implements DocumentServiceInterface
{
    use NotifiesOwner;

    public function __construct(
        private readonly DocumentRepositoryInterface $documentRepository,
        private readonly TemplateRepositoryInterface $templateRepository,
        private readonly SnapshotServiceInterface $snapshotService,
        private readonly DocumentBlockService $documentBlockService,
        private readonly DocumentVersionService $documentVersionService,
        private readonly DocumentShareService $documentShareService,
        private readonly DocumentStateService $documentStateService,
        private readonly DocumentReviewService $documentReviewService,
        private readonly EntityVersionRepositoryInterface $entityVersionRepository,
        private readonly DocumentBlockRepositoryInterface $documentBlockRepository,
        private readonly TemplateContextResolver $contextResolver,
        private readonly AcademicHierarchyRepositoryInterface $academicHierarchyRepository,
        private readonly TeamReadRepositoryInterface $teamReadRepository,
        private readonly NotificationPublisher $notificationPublisher,
        private readonly DocumentReviewModeResolver $documentReviewModeResolver,
        private readonly UserDirectoryRepositoryInterface $userDirectoryRepository,
        private readonly CommentRepositoryInterface $commentRepository,
        private readonly EntityVersionDestroyService $entityVersionDestroyService,
        private readonly DocumentReviewerResolutionService $reviewerResolution,
        private readonly DocumentPresentationService $presentation,
        private readonly DocumentMigrationService $migration,
        private readonly DocumentAcademicListFilterResolver $academicListFilterResolver,
    ) {}

    /**
     * Canónico: devuelve el DTO del documento. Lanza ModelNotFoundException
     * si no existe.
     */
    public function findOrFail(string $id): DocumentDto
    {
        return DocumentDto::fromModel($this->documentRepository->findOrFail($id));
    }

    /**
     * Aplica el callback de presentación (adjunta atributos derivados sobre el
     * Model: can_clone, team embebido, …) y convierte a DTO. Patrón espejo del
     * `$beforeMap` de {@see self::paginate}.
     *
     * @param  callable(Document): void|null  $beforeMap
     */
    private function toDto(Document $document, ?callable $beforeMap = null): DocumentDto
    {
        if ($beforeMap !== null) {
            $beforeMap($document);
        }

        return DocumentDto::fromModel($document);
    }

    /**
     * Variante de uso interno: devuelve el Model. Necesario cuando el caller
     * adjunta atributos derivados (`can_clone`, `review_mode`, etc.) antes de
     * representar como DTO, o cuando invoca `authorize($ability, $model)`.
     */
    public function findModelOrFail(string $id): Document
    {
        return $this->documentRepository->findOrFail($id);
    }

    public function findModelOrFailWithoutUserAccess(string $id): Document
    {
        return $this->documentRepository->findOrFailForRefreshAfterMutation($id);
    }

    public function resolveDocumentWithPublishedFallback(string $id): Document
    {
        try {
            return $this->findModelOrFail($id);
        } catch (ModelNotFoundException) {
            $doc = $this->findModelOrFailWithoutUserAccess($id);
            if (! $this->hasPublishedSnapshot($doc->id)) {
                abort(404);
            }

            return $doc;
        }
    }

    public function hasPublishedSnapshot(string $id): bool
    {
        return $this->entityVersionRepository->findLatestPublishedMetaForVersionable(Document::class, $id) !== null;
    }

    public function findLatestPublishedVersion(string $documentId): ?EntityVersion
    {
        return $this->entityVersionRepository->findLatestPublishedForEntity(Document::class, $documentId);
    }

    /**
     * Crea un documento a partir de un DTO.
     *
     * @param  callable(Document): void|null  $beforeMap
     */
    public function create(CreateDocumentDto $dto, ?callable $beforeMap = null): DocumentDto
    {
        $this->templateRepository->findOrFail($dto->templateId);

        if ($dto->templateVersionId !== null) {
            $ev = $this->entityVersionRepository->findPublishedByIdForVersionable(
                $dto->templateVersionId,
                Template::class,
                $dto->templateId,
            );
            if ($ev === null) {
                throw ValidationException::withMessages([
                    'template_version_id' => [__('validation.template_version.invalid')],
                ]);
            }
        } else {
            $ev = $this->entityVersionRepository->findLatestPublishedForEntity(Template::class, $dto->templateId);
            if ($ev === null) {
                throw ValidationException::withMessages([
                    'template_id' => [__('validation.template.no_published')],
                ]);
            }
        }

        $snapshot = $this->documentBlockService->templatePublicationDefinitionRowsFromEntityVersion((string) $ev->id);
        if ($snapshot === []) {
            throw ValidationException::withMessages([
                'template_id' => [__('validation.template.no_blocks')],
            ]);
        }

        $migrated = $dto->migratedBlockContent ?? [];
        $this->documentBlockService->assertMigratedBlocksExist($snapshot, $migrated);

        $blockRows = collect($snapshot)
            ->sortBy(fn ($b) => $b['sort_order'] ?? 0)
            ->map(function (array $b) use ($migrated): array {
                $state = (string) ($b['block_state'] ?? 'editable');
                $templateBlockId = (string) $b['id'];

                // Editables: vacío en BD; el docente ve default_content solo como guía en UI.
                $content = $state === 'editable' ? null : ($b['default_content'] ?? null);

                // Paso de migración: precarga el contenido antiguo salvo en bloques bloqueados.
                if ($state !== 'locked' && array_key_exists($templateBlockId, $migrated)) {
                    $content = $migrated[$templateBlockId];
                }

                return [
                    'template_block_id' => $templateBlockId,
                    'content' => $content,
                    'sort_order' => (int) ($b['sort_order'] ?? 0),
                ];
            })
            ->values()
            ->all();

        $templateMeta = is_array($ev->snapshot_data ?? null) ? ($ev->snapshot_data['template'] ?? null) : null;
        $ctx = $this->contextResolver->resolve($dto, is_array($templateMeta) ? $templateMeta : null);

        $documentDeadline = $this->resolveDocumentDeliveryDeadlineForCreate(
            is_array($templateMeta) ? $templateMeta : null,
            $dto->templateId,
        );
        $this->assertDocumentMetadataInvariantsForMutation($dto->title, $documentDeadline);

        return $this->toDto($this->documentRepository->createDocumentWithBlocks([
            'process_id' => $dto->processId,
            'template_id' => $dto->templateId,
            'template_version_id' => (string) $ev->id,
            'title' => $dto->title,
            'study_type_id' => $ctx->studyTypeId,
            'study_id' => $ctx->studyId,
            'module_id' => $ctx->moduleId,
            'team_id' => $ctx->teamId,
            'delivery_deadline' => $documentDeadline,
            'created_by' => $dto->createdBy,
            'owner_id' => $dto->ownerId,
            'status' => 'draft',
        ], $blockRows), $beforeMap);
    }

    /**
     * Clona un documento origen hacia uno nuevo en borrador.
     *
     * Si existe al menos una versión publicada en {@see DocumentVersion}, el borrador copiado se materializa desde el
     * último snapshot con trigger_event «published» (no desde los bloques vivos del documento).
     *
     * @param  callable(Document): void|null  $beforeMap
     */
    public function clone(string $sourceDocumentId, string $actorId, ?callable $beforeMap = null): DocumentDto
    {
        $copy = $this->documentRepository->transaction(function () use ($sourceDocumentId, $actorId) {
            $source = $this->documentRepository->findOrFail($sourceDocumentId);

            $publishedSnapshot = $this->documentRepository->findLatestPublishedDocumentVersion($sourceDocumentId);

            $resolvedPublish = $publishedSnapshot !== null ? $publishedSnapshot->resolvedSnapshotData() : null;
            if ($publishedSnapshot !== null && is_array($resolvedPublish)) {
                $snap = $resolvedPublish;
                $docSnap = isset($snap['document']) && is_array($snap['document']) ? $snap['document'] : [];
                $blockSnapshots = isset($snap['blocks']) && is_array($snap['blocks']) ? $snap['blocks'] : [];
                $blockRows = $this->cloneBlockRowsFromSnapshotBlocks($blockSnapshots, $actorId);

                if ($blockRows !== []) {
                    $attributes = $this->cloneDocumentAttributesFromPublishedSnapshot($source, $docSnap, $actorId);

                    return $this->documentRepository->createDocumentWithBlocks(
                        $attributes,
                        $blockRows,
                    );
                }
            }

            $this->documentRepository->loadOrderedBlocks($source);

            /** @var list<array{template_block_id: string, content: mixed, sort_order: int, is_filled?: bool, last_edited_by?: ?string}> $blockRows */
            $blockRows = $source->blocks->map(function (DocumentBlock $b) use ($actorId): array {
                $row = [
                    'template_block_id' => (string) $b->template_block_id,
                    'content' => $b->content,
                    'sort_order' => (int) $b->sort_order,
                    'is_filled' => (bool) $b->is_filled,
                ];
                if ($b->is_filled) {
                    $row['last_edited_by'] = $actorId;
                }

                return $row;
            })->all();

            $templateId = (string) $source->template_id;
            $publishedTemplateVersionId = $this->resolvePublishedTemplateVersionIdForClone(
                $templateId,
                is_string($source->template_version_id) ? $source->template_version_id : null,
            );
            $this->assertDocumentMetadataInvariantsForMutation(
                (string) $source->title,
                $source->delivery_deadline,
            );

            return $this->documentRepository->createDocumentWithBlocks([
                'process_id' => $source->process_id,
                'template_id' => $templateId,
                'template_version_id' => $publishedTemplateVersionId,
                'title' => $source->title.' (copia)',
                'study_type_id' => $source->study_type_id,
                'study_id' => $source->study_id,
                'module_id' => $source->module_id,
                'team_id' => $source->team_id,
                'delivery_deadline' => $this->clearPastDeliveryDeadline($source->delivery_deadline),
                'created_by' => $actorId,
                'owner_id' => $actorId,
                'status' => 'draft',
            ], $blockRows);
        });

        return $this->toDto($copy, $beforeMap);
    }

    /**
     * @param  array<int, mixed>  $blockSnapshots
     * @return list<array{template_block_id: string, content: mixed, sort_order: int, is_filled?: bool, last_edited_by?: ?string}>
     */
    private function cloneBlockRowsFromSnapshotBlocks(array $blockSnapshots, string $actorId): array
    {
        $rows = [];
        foreach ($blockSnapshots as $b) {
            if (! is_array($b)) {
                continue;
            }

            $tid = $b['template_block_id'] ?? null;
            if (! is_string($tid) || $tid === '') {
                continue;
            }

            $isFilled = (bool) ($b['is_filled'] ?? false);
            $row = [
                'template_block_id' => $tid,
                'content' => $b['content'] ?? null,
                'sort_order' => isset($b['sort_order']) ? (int) $b['sort_order'] : 0,
                'is_filled' => $isFilled,
            ];
            if ($isFilled) {
                $row['last_edited_by'] = $actorId;
            }

            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * Metadatos para el documento copiado: ancla de plantilla y contexto académico según el último snapshot publicado;
     * proceso y fechas de programación se heredan del documento vivo (no figuran en el snapshot).
     *
     * @param  array<string, mixed>  $docSnap
     * @return array<string, mixed>
     */
    private function cloneDocumentAttributesFromPublishedSnapshot(Document $source, array $docSnap, string $actorId): array
    {
        $processId = isset($docSnap['process_id']) && is_string($docSnap['process_id']) && $docSnap['process_id'] !== ''
            ? $docSnap['process_id']
            : $source->process_id;
        $templateId = isset($docSnap['template_id']) && is_string($docSnap['template_id']) && $docSnap['template_id'] !== ''
            ? $docSnap['template_id']
            : (string) $source->template_id;

        $templateVersionId = $docSnap['template_version_id'] ?? $source->template_version_id;
        if ($templateVersionId !== null && ! is_string($templateVersionId)) {
            $templateVersionId = $source->template_version_id;
        }
        $templateVersionId = $this->resolvePublishedTemplateVersionIdForClone(
            $templateId,
            is_string($templateVersionId) ? $templateVersionId : null,
        );

        $titleBase = isset($docSnap['title']) && is_string($docSnap['title'])
            ? $docSnap['title']
            : (string) $source->title;
        $deliveryDeadline = array_key_exists('delivery_deadline', $docSnap)
            ? $docSnap['delivery_deadline']
            : $source->delivery_deadline;
        $this->assertDocumentMetadataInvariantsForMutation($titleBase, $deliveryDeadline);

        return [
            'process_id' => $processId,
            'template_id' => $templateId,
            'template_version_id' => $templateVersionId,
            'title' => $titleBase.' (copia)',
            'study_type_id' => array_key_exists('study_type_id', $docSnap) ? $docSnap['study_type_id'] : $source->study_type_id,
            'study_id' => array_key_exists('study_id', $docSnap) ? $docSnap['study_id'] : $source->study_id,
            'module_id' => array_key_exists('module_id', $docSnap) ? $docSnap['module_id'] : $source->module_id,
            'team_id' => array_key_exists('team_id', $docSnap) ? $docSnap['team_id'] : $source->team_id,
            // Un clon es para un curso nuevo: una fecha límite ya vencida se limpia
            // para que el editor obligue a fijar una nueva (validación de paso 1).
            'delivery_deadline' => $this->clearPastDeliveryDeadline($deliveryDeadline),
            'created_by' => $actorId,
            'owner_id' => $actorId,
            'status' => 'draft',
        ];
    }

    private function resolvePublishedTemplateVersionIdForClone(string $templateId, ?string $candidateVersionId): ?string
    {
        if (is_string($candidateVersionId) && $candidateVersionId !== '') {
            $candidate = $this->entityVersionRepository->findPublishedByIdForVersionable(
                $candidateVersionId,
                Template::class,
                $templateId,
            );
            if ($candidate !== null && (int) $candidate->version_number > 0) {
                return (string) $candidate->id;
            }
        }

        $latestPublished = $this->entityVersionRepository->findLatestPublishedForEntity(Template::class, $templateId);
        if ($latestPublished === null || (int) $latestPublished->version_number <= 0) {
            return null;
        }

        return (string) $latestPublished->id;
    }

    /**
     * Actualiza metadatos editables del documento.
     *
     * @param  array<string, mixed>  $attributes
     * @param  callable(Document): void|null  $beforeMap
     */
    public function update(string $documentId, array $attributes, ?callable $beforeMap = null): DocumentDto
    {
        unset($attributes['delivery_deadline']);

        $updated = $this->documentRepository->transaction(function () use ($documentId, $attributes): Document {
            $document = $this->documentRepository->findOrFailForUpdate($documentId);

            if (! in_array($document->status, ['draft', 'rejected'], true)) {
                throw ValidationException::withMessages([
                    'status' => [__('validation.document.edit_state')],
                ]);
            }

            $merged = $this->normalizeUpdateAttributesAgainstDocumentAndTemplate($document, $attributes);
            $this->assertDocumentMetadataInvariantsForMutation(
                is_string($merged['title'] ?? null) ? $merged['title'] : (string) $document->title,
                $merged['delivery_deadline'] ?? $document->delivery_deadline,
            );

            return $this->documentRepository->updateDocumentMetadata($document, $merged);
        });

        return $this->toDto($updated, $beforeMap);
    }

    /**
     * Borrado lógico del documento.
     * Si existe versión publicada + borrador activo, descarta el borrador y restaura la publicada.
     * Si nunca fue publicado, elimina la entidad completa.
     */
    public function delete(string $documentId, string $actorId): void
    {
        $this->documentRepository->transaction(function () use ($documentId, $actorId): void {
            $document = $this->documentRepository->findOrFailForUpdate($documentId);

            $latestPublished = $this->entityVersionRepository->findLatestPublishedForEntity(Document::class, $documentId);
            if ($latestPublished !== null) {
                $this->documentRepository->loadHeadVersion($document);
                $head = $document->headVersion;

                if ($head !== null && (int) $head->version_number === 0 && in_array((string) $head->status, ['draft', 'in_review', 'rejected'], true)) {
                    // Published version exists + working draft → discard draft, restore published.
                    $this->destroyVersion($documentId, (string) $head->id, $actorId);

                    return;
                }

                throw ValidationException::withMessages([
                    'document' => [__('validation.document.delete_published')],
                ]);
            }

            $this->documentRepository->delete($document);
        });
    }

    /**
     * Opciones de creación de documento disponibles para un módulo.
     *
     * @return list<CreationOptionDto>
     */
    public function creationOptionsForModule(string $moduleId): array
    {
        $templates = $this->templateRepository->listPublishedByModule($moduleId);
        if ($templates->isEmpty()) {
            return [];
        }

        $templateIds = $templates->pluck('id')->map(fn ($id) => (string) $id)->values()->all();

        // Se ofrece la última versión publicada, con sus datos y no los del borrador en curso.
        $publishedById = $this->entityVersionRepository->findLatestPublishedEntityVersionsByVersionableIds(
            Template::class,
            $templateIds,
        );
        $templates = $templates
            ->filter(fn (Template $template): bool => $publishedById->has((string) $template->id))
            ->each(fn (Template $template) => $template->setRelation('headVersion', $publishedById->get((string) $template->id)));

        // Batch: one query for all distinct team names.
        $teamIds = $templates->pluck('team_id')->filter()->map(fn ($id) => (string) $id)->unique()->values()->all();
        $teamNames = $this->teamReadRepository->getTeamNamesByIds($teamIds);

        $options = [];
        foreach ($templates as $template) {
            $options[] = new CreationOptionDto(
                templateId: (string) $template->id,
                templateVersionId: (string) $template->headVersion->id,
                processId: (string) $template->process_id,
                name: (string) $template->name,
                description: $template->description,
                visibilityLevel: $template->visibility_level instanceof TemplateVisibilityLevel
                    ? $template->visibility_level->value
                    : (string) $template->visibility_level,
                teamId: $template->team_id !== null ? (string) $template->team_id : null,
                teamName: $template->team_id !== null
                    ? ($teamNames[(string) $template->team_id] ?? null)
                    : null,
            );
        }

        return $options;
    }

    /**
     * Crea un documento desde la vista de módulo resolviendo plantilla/version disponibles.
     *
     * @param  callable(Document): void|null  $beforeMap
     */
    public function createFromModule(
        string $moduleId,
        string $creatorId,
        string $processId,
        ?string $templateVersionId = null,
        ?callable $beforeMap = null,
    ): DocumentDto {
        $options = $this->creationOptionsForModule($moduleId);
        if ($options === []) {
            throw ValidationException::withMessages([
                'module_id' => [__('validation.module.no_templates')],
            ]);
        }

        $selected = null;
        if ($templateVersionId !== null) {
            foreach ($options as $option) {
                if ($option->templateVersionId === $templateVersionId) {
                    $selected = $option;
                    break;
                }
            }

            if ($selected === null) {
                throw ValidationException::withMessages([
                    'template_version_id' => [__('validation.template_version.unavailable')],
                ]);
            }
        } elseif (count($options) === 1) {
            $selected = $options[0];
        } else {
            throw ValidationException::withMessages([
                'template_version_id' => [__('validation.template.select_required')],
            ]);
        }

        if ($selected->processId !== $processId) {
            throw ValidationException::withMessages([
                'process_id' => [__('validation.process.mismatch')],
            ]);
        }

        $moduleContext = $this->documentRepository->findModuleContext($moduleId);
        if ($moduleContext === null) {
            throw ValidationException::withMessages([
                'module_id' => [__('validation.module.not_found')],
            ]);
        }

        return $this->create(new CreateDocumentDto(
            templateId: $selected->templateId,
            title: 'Nueva Programación Didáctica',
            createdBy: $creatorId,
            ownerId: $creatorId,
            processId: $processId,
            studyTypeId: $moduleContext['study_type_id'],
            studyId: $moduleContext['study_id'],
            moduleId: $moduleContext['module_id'],
            deliveryDeadline: null,
            templateVersionId: $selected->templateVersionId,
        ), $beforeMap);
    }

    /**
     * Comparación ligera entre la versión de plantilla anclada al documento y la última publicada.
     */
    public function templateVersionStatus(string $documentId): TemplateVersionStatusDto
    {
        return $this->migration->templateVersionStatus($documentId);
    }

    public function migrationPayload(string $sourceDocumentId, ?EntityVersion $published = null): DocumentMigrationPayloadDto
    {
        return $this->migration->migrationPayload($sourceDocumentId, $published?->snapshot_data);
    }

    /**
     * Crea o actualiza un compartido del documento (solo titular vía policy en controlador).
     */
    public function upsertDocumentShare(
        string $documentId,
        string $targetUserId,
        string $permission,
        string $actorId,
    ): DocumentShareResultDto {
        return $this->documentShareService->upsertDocumentShare(
            $documentId,
            $targetUserId,
            $permission,
            $actorId,
        );
    }

    /**
     * Elimina un compartido (idempotente si no existía).
     */
    public function removeDocumentShare(string $documentId, string $targetUserId, string $actorId): void
    {
        $this->documentShareService->removeDocumentShare($documentId, $targetUserId, $actorId);
    }

    /**
     * Anota en cada documento si el visor accede vía `document_shares` y con qué permiso (listado / detalle).
     *
     * @param  Collection<int, Document>  $documents
     */
    public function attachShareMetadataForViewer(Collection $documents, string $viewerId): void
    {
        $this->documentShareService->attachShareMetadataForViewer($documents, $viewerId);
    }

    /**
     * Listado paginado de documentos con filtros de dominio (ADR-C).
     *
     * Enriquece los modelos de la página actual antes de mapear a DTO (metadatos de
     * publicación, compartición, revisor, etc.). El controller puede pasar un callback
     * para adjuntar presentación (`can_clone`, `team`, …) antes del mapeo.
     *
     * @param  callable(Collection<int, Document>): void|null  $beforeMap
     * @return PaginatedDto<DocumentDto>
     */
    public function paginate(
        DocumentFilterDto $filter,
        JwtUser $viewer,
        ?callable $beforeMap = null,
        ?JwtProfileDto $jwtProfile = null,
    ): PaginatedDto {
        $viewerId = (string) $viewer->getAuthIdentifier();
        $academicFilter = $this->academicListFilterResolver->resolve(
            $filter,
            $viewerId,
            $jwtProfile ?? JwtProfileDto::fromArray(['id' => $viewerId]),
        );
        $paginator = $this->documentRepository->paginate($filter, $academicFilter);
        /** @var Collection<int, Document> $documents */
        $documents = collect($paginator->items());

        if ($documents->isNotEmpty()) {
            $this->attachLatestPublishedVersionMeta($documents);
            $this->attachTemplateVersionNumbers($documents);
            $this->attachShareMetadataForViewer($documents, $viewerId);
            $this->attachIsAssignedReviewerMeta($documents, $viewerId);
            if ($beforeMap !== null) {
                $beforeMap($documents);
            }
            $this->presentation->overlayPublishedVersionForReaders($documents, $viewer);
        }

        return PaginatedDto::fromPaginator(
            $paginator,
            static fn (Document $doc) => DocumentDto::fromModel($doc),
        );
    }

    /**
     * Lista documentos visibles para el usuario actual ordenados por fecha de creación descendente.
     *
     * @return Collection<int, DocumentDto>
     */
    public function listOrderedByCreatedAtDesc(?string $processId = null): Collection
    {
        return $this->documentRepository->listOrderedByCreatedAtDesc($processId)
            ->map(static fn (Document $doc) => DocumentDto::fromModel($doc));
    }

    /**
     * Bloques para mostrar/editar: definición según {@see Document::$template_version_id} y contenido en document_blocks.
     *
     * @return list<BlockDisplayDto>
     */
    public function blocksForDisplay(string $documentId, ?EntityVersion $published = null): array
    {
        return $this->documentBlockService->blocksForDisplay($documentId, $published?->snapshot_data);
    }

    /**
     * Actualiza el contenido de un bloque de documento.
     */
    public function updateBlock(UpdateDocumentBlockDto $dto): BlockUpdateDto
    {
        return $this->documentBlockService->updateBlock($dto);
    }

    public function deleteOptionalBlock(DeleteDocumentBlockDto $dto): void
    {
        $this->documentBlockService->deleteOptionalBlock($dto);
    }

    /**
     * Transiciona el documento a un nuevo estado y emite el evento de dominio DocumentStateChanged.
     *
     * @param  array<string, mixed>  $extraAttributes
     * @param  callable(Document): void|null  $beforeMap
     */
    public function transition(string $documentId, string $newStatus, string $actorId, array $extraAttributes = [], ?callable $beforeMap = null): DocumentDto
    {
        return $this->toDto(
            $this->documentStateService->transition($documentId, $newStatus, $actorId, $extraAttributes),
            $beforeMap,
        );
    }

    /**
     * Publicado → borrador para preparar una nueva versión publicada del mismo expediente.
     *
     * @param  callable(Document): void|null  $beforeMap
     */
    public function startNewRevisionCycle(string $documentId, string $actorId, ?callable $beforeMap = null): DocumentDto
    {
        $draft = $this->documentRepository->transaction(function () use ($documentId, $actorId): Document {
            $document = $this->documentRepository->findOrFailForUpdate($documentId);

            if ($document->status !== 'published') {
                throw ValidationException::withMessages([
                    'status' => [__('validation.document.new_version_state')],
                ]);
            }

            return $this->documentStateService->transition($documentId, 'draft', $actorId, [
                // Igual que en plantillas: quien abre la nueva versión pasa a ser el
                // editor titular del ciclo en curso, evitando dobles editores en borrador.
                'owner_id' => $actorId,
                'created_by' => $actorId,
            ]);
        });

        return $this->toDto($draft, $beforeMap);
    }

    /**
     * @param  callable(Document): void|null  $beforeMap
     */
    public function applyTemplateMigration(ApplyTemplateMigrationDto $dto, ?callable $beforeMap = null): DocumentDto
    {
        return $this->toDto($this->migration->applyTemplateMigration($dto), $beforeMap);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function normalizeUpdateAttributesAgainstDocumentAndTemplate(Document $document, array $attributes): array
    {
        $templateMeta = $this->resolveTemplateMetaForDocument($document);
        if ($templateMeta === null) {
            return $attributes;
        }

        $visibility = $templateMeta['visibility_level'] ?? null;
        if (! is_string($visibility) || $visibility === '') {
            return $attributes;
        }

        $visibilityLevel = TemplateVisibilityLevel::from($visibility);

        $ctx = new AcademicScopeContext(
            visibilityLevel: $visibilityLevel,
            templateStudyTypeId: isset($templateMeta['study_type_id']) && is_string($templateMeta['study_type_id']) && $templateMeta['study_type_id'] !== ''
                ? $templateMeta['study_type_id']
                : null,
            templateStudyId: isset($templateMeta['study_id']) && is_string($templateMeta['study_id']) && $templateMeta['study_id'] !== ''
                ? $templateMeta['study_id']
                : null,
            templateModuleId: isset($templateMeta['module_id']) && is_string($templateMeta['module_id']) && $templateMeta['module_id'] !== ''
                ? $templateMeta['module_id']
                : null,
            entityStudyTypeId: is_string($document->study_type_id) && $document->study_type_id !== '' ? $document->study_type_id : null,
            entityStudyId: is_string($document->study_id) && $document->study_id !== '' ? $document->study_id : null,
            entityModuleId: is_string($document->module_id) && $document->module_id !== '' ? $document->module_id : null,
            onModuleConflict: 'El documento debe mantenerse en el mismo módulo de la plantilla.',
            onStudyConflict: 'El documento debe mantenerse en el mismo estudio de la plantilla.',
            onModuleStudyMismatch: 'El módulo debe pertenecer al mismo estudio de la plantilla.',
            onModuleTypeMismatch: 'El módulo debe pertenecer a un estudio del mismo tipo que la plantilla.',
            onStudyTypeMismatch: 'El estudio debe pertenecer al mismo tipo de estudio de la plantilla.',
            onModuleNotFound: 'El módulo seleccionado no existe.',
            onStudyModuleMismatch: 'El estudio indicado no corresponde con el módulo seleccionado.',
            strictTemplateIds: false,
        );

        $normalized = AcademicScopeNormalizer::normalize($this->academicHierarchyRepository, $ctx, $attributes);
        $this->assertTeamFitsTemplate($document, $visibilityLevel, $normalized);

        return $normalized;
    }

    /**
     * Las mismas reglas que al crear el documento ({@see TemplateContextResolver}): el equipo solo
     * se elige con una plantilla global, y en lugar de un contexto académico.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function assertTeamFitsTemplate(Document $document, TemplateVisibilityLevel $level, array $attributes): void
    {
        if (! array_key_exists('team_id', $attributes) || $attributes['team_id'] === $document->team_id) {
            return;
        }

        $hasAcademicContext = array_filter([
            ...$document->only(['study_type_id', 'study_id', 'module_id']),
            ...array_intersect_key($attributes, array_flip(['study_type_id', 'study_id', 'module_id'])),
        ]) !== [];
        $error = match ($level) {
            TemplateVisibilityLevel::Global => $hasAcademicContext ? 'global_team_or_context' : null,
            TemplateVisibilityLevel::Team => 'team_same_team',
            TemplateVisibilityLevel::Personal => 'personal_no_context_change',
            TemplateVisibilityLevel::Module => 'module_no_team',
            TemplateVisibilityLevel::Study => 'study_no_team',
            TemplateVisibilityLevel::StudyType => 'study_type_no_team',
        };
        // Quitar el equipo solo choca con una plantilla de equipo, que es de quien lo hereda.
        if ($error !== null && ($attributes['team_id'] !== null || $level === TemplateVisibilityLevel::Team)) {
            throw ValidationException::withMessages(['team_id' => [__("validation.template_context.{$error}")]]);
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function resolveTemplateMetaForDocument(Document $document): ?array
    {
        $templateId = (string) $document->template_id;
        if ($templateId === '') {
            return null;
        }

        $templateVersionId = $document->template_version_id;
        if (is_string($templateVersionId) && $templateVersionId !== '') {
            $entityVersion = $this->entityVersionRepository->findPublishedByIdForVersionable(
                $templateVersionId,
                Template::class,
                $templateId,
            );
            if ($entityVersion !== null && is_array($entityVersion->snapshot_data)) {
                $templateMeta = $entityVersion->snapshot_data['template'] ?? null;
                if (is_array($templateMeta)) {
                    return $templateMeta;
                }
            }
        }

        $latestPublished = $this->entityVersionRepository->findLatestPublishedForEntity(Template::class, $templateId);
        if ($latestPublished === null || ! is_array($latestPublished->snapshot_data)) {
            return null;
        }

        $templateMeta = $latestPublished->snapshot_data['template'] ?? null;

        return is_array($templateMeta) ? $templateMeta : null;
    }

    /**
     * Fecha límite de validación del documento: se define en la plantilla y se copia al crear.
     *
     * @param  array<string, mixed>|null  $publishedTemplateMeta
     */
    private function resolveDocumentDeliveryDeadlineForCreate(?array $publishedTemplateMeta, string $templateId): ?string
    {
        $raw = is_array($publishedTemplateMeta)
            ? ($publishedTemplateMeta['document_delivery_deadline'] ?? null)
            : null;

        if ($raw === null || $raw === '') {
            $template = $this->templateRepository->findOrFail($templateId);
            $raw = $template->document_delivery_deadline;
        }

        $normalized = TemplateHeadSnapshot::normalizeDeadlineForSnapshot($raw);
        if ($normalized === null || trim($normalized) === '') {
            throw ValidationException::withMessages([
                'template_id' => [__('validation.template.document_deadline_required')],
            ]);
        }

        $templateValidationRaw = is_array($publishedTemplateMeta)
            ? ($publishedTemplateMeta['delivery_deadline'] ?? null)
            : null;
        if ($templateValidationRaw === null || $templateValidationRaw === '') {
            $template = $this->templateRepository->findOrFail($templateId);
            $templateValidationRaw = $template->delivery_deadline;
        }
        $templateValidationAt = TemplateHeadSnapshot::normalizeDeadlineForSnapshot($templateValidationRaw);
        if ($templateValidationAt !== null && $normalized < $templateValidationAt) {
            throw ValidationException::withMessages([
                'template_id' => [__('validation.template.document_deadline_before_template')],
            ]);
        }

        return $normalized;
    }

    private function clearPastDeliveryDeadline(mixed $deadline): mixed
    {
        return CloneDeadlinePolicy::clearIfPast($deadline);
    }

    private function assertDocumentMetadataInvariantsForMutation(string $title, mixed $deliveryDeadline): void
    {
        if (trim($title) === '') {
            throw ValidationException::withMessages([
                'title' => [__('validation.document.title_required')],
            ]);
        }

        if ($deliveryDeadline === null || (is_string($deliveryDeadline) && trim($deliveryDeadline) === '')) {
            throw ValidationException::withMessages([
                'delivery_deadline' => [__('validation.document.deadline_required')],
            ]);
        }
    }

    /**
     * Descarta la versión de trabajo del documento y restaura la última publicación.
     */
    public function destroyVersion(string $documentId, string $versionId, string $actorId): Document
    {
        return $this->documentRepository->transaction(function () use ($documentId, $versionId) {
            $document = $this->documentRepository->findOrFailForUpdate($documentId);
            $this->documentRepository->loadHeadVersion($document);
            $head = $document->headVersion;

            // Shared guards + entity_version reset (delegated to EntityVersionDestroyService).
            $publishedSnapshot = $this->entityVersionDestroyService->assertAndResetToPublished(
                entityClass: Document::class,
                entityId: $documentId,
                targetVersionId: $versionId,
                head: $head,
                notCurrentMessage: 'Solo se puede descartar la versión de trabajo actual del documento.',
                statusMessage: 'Solo se pueden descartar versiones no publicadas (draft/in_review/rejected).',
                noPublishedMessage: 'No existe una versión publicada a la que restaurar.',
            );

            $publishedBlocks = isset($publishedSnapshot['blocks']) && is_array($publishedSnapshot['blocks'])
                ? $publishedSnapshot['blocks']
                : [];

            // Domain-specific restoration (blocks + reviews + status sync) remains here.
            $this->restorePublishedDocumentBlocks($documentId, $publishedBlocks);
            $this->documentRepository->deleteReviewsForDocument($documentId);

            // Re-sincroniza estado de cabecera delegado tras restaurar snapshot.
            $this->documentRepository->mergeHeadWorkingCopy($document, [
                'status' => 'published',
            ]);

            return $this->documentRepository->findOrFailForRefreshAfterMutation($documentId);
        });
    }

    /**
     * Restaura los bloques de un documento desde una versión publicada.
     *
     * @param  list<array<string, mixed>>  $publishedBlocks
     */
    private function restorePublishedDocumentBlocks(string $documentId, array $publishedBlocks): void
    {
        $existingByTemplateBlock = $this->documentBlockRepository
            ->listByDocumentKeyedByTemplateBlock($documentId)
            ->filter(fn (DocumentBlock $block): bool => is_string($block->template_block_id) && $block->template_block_id !== '');

        $seenTemplateBlockIds = [];
        foreach ($publishedBlocks as $index => $row) {
            if (! is_array($row)) {
                continue;
            }

            $templateBlockId = isset($row['template_block_id']) && is_string($row['template_block_id']) && $row['template_block_id'] !== ''
                ? $row['template_block_id']
                : null;
            if ($templateBlockId === null) {
                continue;
            }

            $seenTemplateBlockIds[] = $templateBlockId;

            $payload = [
                'content' => array_key_exists('content', $row) ? $row['content'] : null,
                'is_filled' => (bool) ($row['is_filled'] ?? false),
                'sort_order' => isset($row['sort_order']) ? (int) $row['sort_order'] : $index,
                'last_edited_by' => isset($row['last_edited_by']) && is_string($row['last_edited_by']) ? $row['last_edited_by'] : null,
                'locked_by' => isset($row['locked_by']) && is_string($row['locked_by']) ? $row['locked_by'] : null,
                'locked_at' => isset($row['locked_at']) && is_string($row['locked_at']) && trim($row['locked_at']) !== '' ? $row['locked_at'] : null,
            ];

            /** @var DocumentBlock|null $existing */
            $existing = $existingByTemplateBlock->get($templateBlockId);
            if ($existing !== null) {
                $this->documentBlockRepository->updateBlockAttributes($existing, $payload);

                continue;
            }

            // La fila puede seguir ahí, borrada en el borrador que se descarta: se recupera.
            $this->documentBlockRepository->insertDocumentBlock([
                'document_id' => $documentId,
                'template_block_id' => $templateBlockId,
                ...$payload,
            ]);
        }

        if ($seenTemplateBlockIds === []) {
            $this->documentBlockRepository->deleteAllForDocument($documentId);

            return;
        }

        $this->documentBlockRepository->deleteForDocumentExceptTemplateBlocks($documentId, $seenTemplateBlockIds);
    }

    /**
     * Envia el documento a revisión.
     */
    public function submitToReview(string $documentId, string $actorId, string $changelog, ?callable $beforeMap = null): DocumentDto
    {
        $normalizedChangelog = VersionSubmissionChangelog::normalize($changelog);

        $model = $this->documentRepository->transaction(function () use ($documentId, $actorId, $normalizedChangelog): Document {
            $document = $this->documentRepository->findOrFailForUpdate($documentId);

            if (! in_array($document->status, ['draft', 'rejected'], true)) {
                throw ValidationException::withMessages([
                    'status' => [__('validation.document.submit_state')],
                ]);
            }

            $this->documentBlockService->assertMandatoryBlocksAreFilled($documentId);

            $this->documentRepository->deleteReviewsForDocument($documentId);
            $this->documentRepository->updateHeadVersionChangelog($documentId, $normalizedChangelog);

            $candidates = $this->reviewerResolution->resolveReviewCandidatesFromTemplateVersion($document);

            if ($candidates === []) {
                // No resolvable reviewer pool for this document → auto-publish regardless of
                // visibility level. The template may simply have no validators configured, which
                // is a valid state (e.g. personal use, or a coordinator who skipped step 3).
                $this->documentStateService->transition($documentId, 'published', $actorId);

                $this->snapshotService->createDocumentSnapshot(new CreateDocumentSnapshotDto(
                    documentId: $documentId,
                    triggerEvent: 'published',
                    triggeredBy: $actorId,
                    notes: $normalizedChangelog,
                ));
                $this->documentRepository->clearHeadVersionChangelog($documentId);

                $autoPublished = $this->documentRepository->findOrFailForRefreshAfterMutation($documentId);

                $this->notifyDocumentPublished($autoPublished);

                return $autoPublished;
            }

            $this->documentRepository->loadOrderedBlocks($document);
            $blocksSnapshot = $document->blocks->map(fn ($b) => [
                'document_block_id' => (string) $b->id,
                'template_block_id' => (string) $b->template_block_id,
                'sort_order' => (int) $b->sort_order,
                'content' => $b->content,
            ])->values()->all();

            $headVersion = $document->headVersion;
            if ($headVersion !== null) {
                $this->entityVersionRepository->update($headVersion, [
                    'change_set' => VersionSubmissionCycles::append($headVersion->change_set, $actorId, $blocksSnapshot),
                ]);
            }

            $reviewMode = $this->documentReviewModeResolver->resolve($document);
            $document = $this->documentStateService->transition($documentId, 'in_review', $actorId, ['review_mode' => $reviewMode]);
            $this->documentRepository->createPendingReviews($documentId, $candidates);

            $this->notifyReviewersOfValidationRequest($document, $candidates, $reviewMode);

            // DMS-B11: resolvemos los nombres de revisores en una sola consulta
            // (antes 1 findNameById por candidato dentro del array_map → N+1).
            $reviewerNames = $this->userDirectoryRepository->findNamesByIds(
                array_map(static fn (array $c) => (string) $c['reviewer_id'], $candidates),
            );

            DocumentSubmittedForReview::dispatch(
                $documentId,
                $actorId,
                $reviewMode,
                array_map(fn (array $c) => [
                    'id' => $c['reviewer_id'],
                    'name' => $reviewerNames[$c['reviewer_id']] ?? null,
                    'stage' => $c['stage'],
                ], $candidates),
                $document->title,
                $document->study_type_id,
                $document->study_id,
                $document->module_id,
                $normalizedChangelog,
            );

            return $document;
        });

        return $this->toDto($model, $beforeMap);
    }

    private function notifyDocumentPublished(Document $document): void
    {
        $recipientId = (string) ($document->owner_id ?: $document->created_by);
        if ($recipientId === '') {
            return;
        }

        $this->publishAfterCommit(
            $recipientId,
            'document.published',
            title: 'Documento publicado',
            body: 'El documento "'.$document->title.'" ha sido publicado correctamente',
            titleKey: 'notifications.document.published.title',
            bodyKey: 'notifications.document.published.body',
            params: ['document_id' => (string) $document->id, 'document_title' => $document->title],
            severity: 'info',
            metadata: ['document_id' => (string) $document->id],
        );
    }

    /**
     * Notifica a los revisores asignados que hay un documento pendiente de revisión.
     *
     * @param  list<array{reviewer_id: string, stage: int}>  $candidates
     */
    private function notifyReviewersOfValidationRequest(Document $document, array $candidates, string $reviewMode): void
    {
        $recipients = ReviewValidationNotificationRecipients::filterForReviewMode(
            $reviewMode,
            $candidates,
        );

        foreach ($recipients as $candidate) {
            $reviewerId = $candidate['reviewer_id'] ?? '';
            if (! is_string($reviewerId) || $reviewerId === '') {
                continue;
            }

            $this->publishAfterCommit(
                $reviewerId,
                'document.validation_requested',
                title: 'Nueva solicitud de revisión',
                body: 'El documento "'.$document->title.'" requiere tu revisión',
                titleKey: 'notifications.document.validation_requested.title',
                bodyKey: 'notifications.document.validation_requested.body',
                params: ['document_id' => (string) $document->id, 'document_title' => $document->title],
                severity: 'high',
                metadata: ['document_id' => (string) $document->id],
            );
        }
    }

    /**
     * Pool de validadores efectivo del documento. Delega en
     * {@see DocumentReviewerResolutionService::getDocumentReviewerPool} (DMS-B07).
     */
    public function getDocumentReviewerPool(Document $document): ReviewerPoolDto
    {
        return $this->reviewerResolution->getDocumentReviewerPool($document);
    }

    /**
     * Publica el documento.
     *
     * @param  callable(Document): void|null  $beforeMap
     */
    public function publishDocument(string $documentId, string $actorId, ?string $changelog, ?callable $beforeMap = null): DocumentDto
    {
        $published = $this->documentRepository->transaction(function () use ($documentId, $actorId, $changelog) {
            $document = $this->documentRepository->findOrFailForUpdate($documentId);

            if (! in_array($document->status, ['draft', 'in_review'], true)) {
                throw ValidationException::withMessages([
                    'status' => [__('validation.document.publish_state')],
                ]);
            }

            if ($document->status === 'draft') {
                $candidates = $this->reviewerResolution->resolveReviewCandidatesFromTemplateVersion($document);
                if ($candidates !== []) {
                    throw ValidationException::withMessages([
                        'reviews' => [__('validation.document.reviews_pending')],
                    ]);
                }

                $this->documentBlockService->assertMandatoryBlocksAreFilled((string) $document->id);
            }

            if ($document->status === 'in_review' && $this->documentRepository->countPendingReviewsForDocument($documentId) > 0) {
                throw ValidationException::withMessages([
                    'reviews' => ['Quedan revisiones pendientes.'],
                ]);
            }

            $this->documentRepository->loadHeadVersion($document);
            $resolvedChangelog = VersionSubmissionChangelog::requireNonEmpty(
                $changelog,
                $document->headVersion?->changelog,
            );

            $this->documentStateService->transition($documentId, 'published', $actorId);
            $this->snapshotService->createDocumentSnapshot(new CreateDocumentSnapshotDto(
                documentId: $documentId,
                triggerEvent: 'published',
                triggeredBy: $actorId,
                notes: $resolvedChangelog,
            ));
            $this->documentRepository->clearHeadVersionChangelog($documentId);

            $refreshed = $this->documentRepository->findOrFailForRefreshAfterMutation($documentId);

            $this->notifyDocumentPublished($refreshed);

            return $refreshed;
        });

        return $this->toDto($published, $beforeMap);
    }

    /**
     * Delega la propiedad del documento a otro usuario.
     * Solo el titular actual puede delegar; esta invariante se refuerza aquí
     * además de en la policy del controlador, para proteger llamadas desde otros entrypoints.
     *
     * @param  callable(Document): void|null  $beforeMap
     */
    public function delegateOwner(string $documentId, string $newOwnerId, string $actorId, ?callable $beforeMap = null): DocumentDto
    {
        [$updated, $previousOwnerId] = $this->documentRepository->transaction(function () use ($documentId, $newOwnerId, $actorId): array {
            $document = $this->documentRepository->findOrFailForUpdate($documentId);

            if ($document->owner_id !== $actorId) {
                throw new AuthorizationException(__('auth.document.delegate_owner_only'));
            }

            if ($newOwnerId === $document->owner_id) {
                throw ValidationException::withMessages([
                    'new_owner_id' => [__('validation.document.new_owner_distinct')],
                ]);
            }

            return [$this->documentRepository->updateOwner($document, $newOwnerId), (string) $document->owner_id];
        });

        $request = request();
        $actorName = $this->userDirectoryRepository->findNameById($actorId) ?? '';

        OwnershipTransferred::dispatch(
            'document',
            (string) $updated->getKey(),
            $previousOwnerId,
            $newOwnerId,
            $actorId,
            $this->userDirectoryRepository->findNameById($previousOwnerId),
            $this->userDirectoryRepository->findNameById($newOwnerId),
            $request?->ip(),
            $request?->userAgent(),
        );

        $this->notifyOwner(
            recipientId: $newOwnerId,
            type: 'document.ownership_transferred',
            title: __('notifications.document.ownership_transferred.title'),
            body: __('notifications.document.ownership_transferred.body', [
                'actor_name' => $actorName,
                'document_title' => $updated->title,
            ]),
            titleKey: 'notifications.document.ownership_transferred.title',
            bodyKey: 'notifications.document.ownership_transferred.body',
            params: [
                'document_id' => (string) $updated->getKey(),
                'document_title' => $updated->title,
                'actor_name' => $actorName,
            ],
            severity: 'info',
            metadata: ['document_id' => (string) $updated->getKey()],
        );

        return $this->toDto($updated, $beforeMap);
    }

    /**
     * Lista las revisiones del documento.
     *
     * @return Collection<int, DocumentReviewDto>
     */
    public function listReviews(string $documentId): Collection
    {
        return $this->documentReviewService->listReviews($documentId);
    }

    /**
     * Aprueba una revisión del documento.
     */
    public function approveReview(string $documentId, string $reviewId, string $actorId, ?string $publicationChangelog = null): DocumentDto
    {
        return $this->documentReviewService->approveReview($documentId, $reviewId, $actorId, $publicationChangelog);
    }

    /**
     * Rechaza una revisión del documento.
     */
    public function rejectReview(string $documentId, string $reviewId, string $actorId, ?string $reason = null): DocumentDto
    {
        return $this->documentReviewService->rejectReview($documentId, $reviewId, $actorId, $reason);
    }

    /**
     * Localiza una versión de documento por su ID.
     */
    public function findDocumentVersionOrFail(string $documentId, string $versionId): DocumentVersionDto
    {
        return $this->documentVersionService->findDocumentVersionOrFail($documentId, $versionId);
    }

    /**
     * Detalle de versión del documento aceptando id legacy o id polimórfico.
     */
    public function findDocumentVersionDetailOrFail(string $documentId, string $versionId): DocumentVersionDetailDto
    {
        return $this->documentVersionService->findDocumentVersionDetailOrFail($documentId, $versionId);
    }

    /**
     * Metadatos de versiones del documento (sin snapshot completo).
     *
     * @return list<DocumentVersionSummaryDto>
     */
    public function listDocumentVersions(string $documentId): array
    {
        return $this->documentVersionService->listDocumentVersions($documentId);
    }

    public function attachLatestPublishedVersionMeta(Collection $documents): void
    {
        $this->presentation->attachLatestPublishedVersionMeta($documents);
    }

    public function attachTemplateVersionNumbers(Collection $documents): void
    {
        $this->presentation->attachTemplateVersionNumbers($documents);
    }

    public function attachIsAssignedReviewerMeta(Collection $documents, string $viewerId): void
    {
        $this->presentation->attachIsAssignedReviewerMeta($documents, $viewerId);
    }

    public function publishedVersionServedTo(JwtUser $viewer, Document $document): ?EntityVersion
    {
        return $this->presentation->publishedVersionServedTo($viewer, $document);
    }

    public function isAssignedReviewer(Document $document, string $viewerId): bool
    {
        return $this->presentation->isAssignedReviewer($document, $viewerId);
    }

    public function getOwnerNameForDocument(string $documentId): string
    {
        return $this->presentation->getOwnerNameForDocument($documentId);
    }

    public function resolveWorkingRevisionConflict(Document $document): WorkingRevisionConflictDto
    {
        return $this->presentation->resolveWorkingRevisionConflict($document);
    }

    public function attachWorkingRevisionPresentationMeta(Document $document): void
    {
        $this->presentation->attachWorkingRevisionPresentationMeta($document);
    }

    public function prepareDocumentForDisplay(
        Document $document,
        ?EntityVersion $latestPublished = null,
        bool $isAssignedReviewer = false,
    ): void {
        $this->presentation->prepareDocumentForDisplay($document, $latestPublished, $isAssignedReviewer);
    }
}
