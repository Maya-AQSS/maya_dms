<?php

declare(strict_types=1);

namespace App\Services;

use App\DTOs\TemplateBlocks\TemplateBlockPayloadDto;
use App\DTOs\Templates\TemplateDto;
use App\Enums\BlockType;
use App\Enums\TemplateVisibilityLevel;
use App\Events\TemplateStateChanged;
use App\Models\Template;
use App\Repositories\Contracts\DocumentRepositoryInterface;
use App\Repositories\Contracts\EntityVersionRepositoryInterface;
use App\Repositories\Contracts\TemplateRepositoryInterface;
use App\Repositories\Contracts\TemplateReviewerRepositoryInterface;
use App\Repositories\Contracts\UserDirectoryRepositoryInterface;
use App\Repositories\Contracts\UserFavoriteRepositoryInterface;
use App\Services\Concerns\NotifiesOwner;
use App\Services\Contracts\EntityVersionLifecycleServiceInterface;
use App\Support\TemplateHeadSnapshot;
use App\Support\VersionSubmissionChangelog;
use Illuminate\Validation\ValidationException;
use Maya\Messaging\Publishers\NotificationPublisher;

class TemplatePublishingService
{
    use NotifiesOwner;

    public function __construct(
        private readonly TemplateRepositoryInterface $templateRepository,
        private readonly TemplateReviewerRepositoryInterface $templateReviewerRepository,
        private readonly DocumentRepositoryInterface $documentRepository,
        private readonly EntityVersionRepositoryInterface $entityVersionRepository,
        private readonly EntityVersionLifecycleServiceInterface $entityVersionLifecycleService,
        private readonly TemplateVersionBlockLayerWriter $templateVersionBlockLayerWriter,
        private readonly UserFavoriteRepositoryInterface $userFavoriteRepository,
        private readonly NotificationPublisher $notificationPublisher,
        private readonly UserDirectoryRepositoryInterface $userDirectoryRepository,
    ) {}

    /**
     * Actualiza estado (y opcionalmente metadatos delegados del cabezal) y emite TemplateStateChanged.
     *
     * @param  array<string, mixed>  $extraHeadAttributes
     */
    public function transitionStatus(
        Template $template,
        string $newStatus,
        string $actorId,
        array $extraHeadAttributes = [],
        ?int $reviewerStage = null,
        ?string $reviewerName = null,
    ): Template {
        $oldStatus = $template->status;
        $updated = $this->templateRepository->update(
            $template,
            array_merge(['status' => $newStatus], $extraHeadAttributes),
        );

        event(new TemplateStateChanged(
            template: $updated,
            oldStatus: $oldStatus,
            newStatus: $newStatus,
            actorId: $actorId,
            reviewerStage: $reviewerStage,
            reviewerName: $reviewerName,
        ));

        return $updated;
    }

    /**
     * Publica la plantilla con un snapshot y emite el evento de dominio TemplatePublished.
     *
     * Con validadores, solo se publica cuando todos han aprobado, sea quien sea el actor;
     * sin validadores, el creador publica directamente, y solo si es personal.
     *
     * Devuelve TemplateDto; la presentación derivada se adjunta sobre el Model con
     * el callback `$beforeMap` antes de la conversión.
     *
     * @param  callable(Template): void|null  $beforeMap
     */
    public function publishWithSnapshot(string $templateId, ?string $changelog, string $actorId, ?callable $beforeMap = null): TemplateDto
    {
        $published = $this->templateRepository->transaction(function () use ($templateId, $changelog, $actorId) {
            $template = $this->templateRepository->findOrFailForUpdate($templateId);

            if (! in_array($template->status, ['draft', 'in_review', 'rejected'], true)) {
                throw ValidationException::withMessages([
                    'status' => [__('validation.template_publish.state')],
                ]);
            }

            $this->assertSharedTemplateHasReviewers($templateId, $template->visibility_level);

            // Fuera de revisión, los estados de los validadores son los del ciclo anterior.
            $isValidated = $template->status === 'in_review'
                ? $this->templateReviewerRepository->allReviewersApproved($templateId)
                : $this->templateRepository->doesntHaveReviewers($templateId);
            if (! $isValidated) {
                throw ValidationException::withMessages([
                    'reviewers' => [__('validation.template_publish.pending_reviewers')],
                ]);
            }

            $reviewer = $this->templateReviewerRepository->findReviewerForTemplate((string) $template->getKey(), $actorId);

            $this->templateReviewerRepository->loadRelationsForSnapshot($template);
            $this->assertBlocksArePublishable(
                $template->blocks->map(fn ($b) => TemplateBlockPayloadDto::fromModel($b))->all(),
                'validation.template_publish',
            );

            $blocksSnapshot = $template->blocks
                ->map(fn ($b) => TemplateBlockPayloadDto::fromModel($b)->toArray())
                ->values()->all();
            $templateReviewersSnapshot = $template->reviewers
                ->map(fn ($r): array => [
                    'user_id' => (string) $r->user_id,
                    'stage' => (int) $r->stage,
                    'status' => (string) ($r->status ?? 'pending'),
                ])
                ->values()
                ->all();
            $documentReviewersSnapshot = $template->documentReviewers
                ->map(fn ($r): array => [
                    'user_id' => (string) $r->user_id,
                    'stage' => (int) $r->stage,
                ])
                ->values()
                ->all();

            $next = $this->entityVersionRepository->nextVersionNumber(Template::class, $templateId);
            $this->templateRepository->loadHeadVersion($template);
            $resolvedChangelog = VersionSubmissionChangelog::requireNonEmpty(
                $changelog,
                $template->headVersion?->changelog,
            );
            $templateFields = data_get($template->headVersion?->snapshot_data, TemplateHeadSnapshot::JSON_TEMPLATE_KEY);
            $templateFields = is_array($templateFields) ? $templateFields : [];

            $snapshotPayload = [
                'template' => [
                    'id' => $template->id,
                    'created_by' => $template->created_by,
                    'process_id' => $template->process_id,
                    'name' => $template->name,
                    'description' => $template->description,
                    'visibility_level' => TemplateHeadSnapshot::normalizeVisibilityForSnapshot($template->visibility_level),
                    'delivery_deadline' => TemplateHeadSnapshot::normalizeDeadlineForSnapshot($template->delivery_deadline),
                    'document_delivery_deadline' => TemplateHeadSnapshot::normalizeDeadlineForSnapshot($template->document_delivery_deadline),
                    'study_type_id' => $template->study_type_id,
                    'study_id' => $template->study_id,
                    'module_id' => $template->module_id,
                    'team_id' => $template->team_id,
                    'review_stages' => (int) $template->review_stages,
                    'review_mode' => (string) $template->review_mode,
                    'document_review_mode' => TemplateHeadSnapshot::resolveDocumentReviewMode($templateFields),
                    'theme_id' => $template->theme_id !== null ? (string) $template->theme_id : null,
                    'status' => 'published',
                    'version' => $next,
                ],
                'blocks' => $blocksSnapshot,
                'reviewers' => [
                    'template_reviewers' => $templateReviewersSnapshot,
                    'document_reviewers' => $documentReviewersSnapshot,
                ],
            ];

            $entityVersion = $this->entityVersionLifecycleService->createPublishedSnapshotVersion(
                Template::class,
                (string) $template->id,
                $next,
                $snapshotPayload,
                $actorId,
                $resolvedChangelog,
            );

            $this->templateVersionBlockLayerWriter->syncLayersForNewPublication($entityVersion->id, (string) $template->id);

            // Migrar favoritos: los que apuntaban a la versión publicada anterior pasan a la nueva.
            if ($entityVersion->baseVersionId !== null) {
                $this->userFavoriteRepository->migrateFavoriteTemplateVersion(
                    $entityVersion->baseVersionId,
                    $entityVersion->id,
                );
            }

            $oldStatus = $template->status;
            $updated = $this->templateRepository->update($template, [
                'status' => 'published',
            ]);

            // Clean submission data from head version via repository
            $this->templateRepository->cleanHeadVersionSubmissionData($templateId);

            // Si la publicación la provoca la aprobación final de un revisor, adjuntamos
            // su etapa y nombre. En publicación directa del creador, $reviewer es null.
            event(new TemplateStateChanged(
                template: $updated,
                oldStatus: $oldStatus,
                newStatus: 'published',
                actorId: $actorId,
                reviewerStage: $reviewer !== null ? (int) $reviewer->stage : null,
                reviewerName: $reviewer !== null ? $this->userDirectoryRepository->findNameById($actorId) : null,
            ));

            $createdBy = is_string($updated->created_by) && $updated->created_by !== '' ? $updated->created_by : null;
            if ($createdBy !== null) {
                $this->notifyOwner(
                    recipientId: $createdBy,
                    type: 'template.published',
                    title: 'Plantilla publicada',
                    body: 'La plantilla "'.$updated->name.'" ha sido publicada correctamente',
                    titleKey: 'notifications.template.published.title',
                    bodyKey: 'notifications.template.published.body',
                    params: ['template_id' => (string) $updated->id, 'template_name' => $updated->name],
                    severity: 'info',
                    metadata: ['template_id' => (string) $updated->id],
                );
            }

            // Notificar a owners de documentos activos que usan esta plantilla
            $affectedOwnerIds = $this->documentRepository->ownerIdsByTemplate((string) $updated->id);
            foreach ($affectedOwnerIds as $ownerId) {
                $this->notifyOwner(
                    recipientId: $ownerId,
                    type: 'template.version.affects_my_document',
                    title: 'Plantilla actualizada',
                    body: 'Una plantilla que afecta a tus documentos "'.$updated->name.'" ha sido actualizada',
                    titleKey: 'notifications.template.version.affects_my_document.title',
                    bodyKey: 'notifications.template.version.affects_my_document.body',
                    params: ['template_id' => (string) $updated->id, 'template_name' => $updated->name, 'version' => $next],
                    severity: 'medium',
                    metadata: ['template_id' => (string) $updated->id, 'version' => $next],
                );
            }

            return $updated;
        });

        if ($beforeMap !== null) {
            $beforeMap($published);
        }

        return TemplateDto::fromModel($published);
    }

    /**
     * Una plantilla que ve alguien más que su autor tiene quien la valide y quien valide sus
     * documentos. Puede ser el propio autor.
     *
     * @throws ValidationException
     */
    public function assertSharedTemplateHasReviewers(string $templateId, TemplateVisibilityLevel $visibility): void
    {
        if ($visibility === TemplateVisibilityLevel::Personal) {
            return;
        }

        if ($this->templateRepository->doesntHaveReviewers($templateId)) {
            throw ValidationException::withMessages([
                'reviewers' => [__('validation.template_review.reviewers_required')],
            ]);
        }

        if ($this->templateRepository->doesntHaveDocumentReviewers($templateId)) {
            throw ValidationException::withMessages([
                'document_reviewers' => [__('validation.template_review.document_reviewers_required')],
            ]);
        }
    }

    /**
     * Lo que debe cumplir el contenido para enviarse a validación o publicarse: es lo mismo
     * por las dos vías.
     *
     * @param  list<TemplateBlockPayloadDto>  $blocks
     * @param  string  $messages  Grupo de textos: `validation.template_review` o `validation.template_publish`.
     *
     * @throws ValidationException
     */
    public function assertBlocksArePublishable(array $blocks, string $messages): void
    {
        $hasEmpty = static fn (string $state): bool => array_any(
            $blocks,
            // Los estructurales sin cuerpo (hoja en blanco) pueden ir vacíos.
            static fn (TemplateBlockPayloadDto $b): bool => (string) $b->blockState === $state
                && ($b->defaultContent === null || $b->defaultContent === [])
                && (! $b->blockType instanceof BlockType || $b->blockType->requiresBodyContent()),
        );

        $error = match (true) {
            $blocks === [] => 'min_blocks',
            ! array_any($blocks, static fn (TemplateBlockPayloadDto $b): bool => in_array((string) $b->blockState, ['editable', 'modifiable'], true)) => 'editable_block',
            $hasEmpty('modifiable') => 'modifiable_not_empty',
            $hasEmpty('locked') => 'locked_not_empty',
            default => null,
        };
        if ($error !== null) {
            throw ValidationException::withMessages(['blocks' => [__("{$messages}.{$error}")]]);
        }
    }
}
