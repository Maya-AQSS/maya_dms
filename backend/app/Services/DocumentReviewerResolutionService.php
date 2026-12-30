<?php

declare(strict_types=1);

namespace App\Services;

use App\DTOs\Documents\ReviewerCandidateDto;
use App\DTOs\Documents\ReviewerPoolDto;
use App\Models\Document;
use App\Models\EntityVersion;
use App\Models\Template;
use App\Repositories\Contracts\EntityVersionRepositoryInterface;
use App\Repositories\Contracts\TemplateRepositoryInterface;
use App\Repositories\Contracts\UserDirectoryRepositoryInterface;
use App\Support\DocumentReviewModeResolver;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * DMS-B07 (cluster A): resolución de candidatos/validadores de revisión de un
 * documento. Extraído de DocumentService para reducir el god-service; mismo
 * comportamiento, mismas fuentes (versión de plantilla anclada → config viva).
 */
class DocumentReviewerResolutionService
{
    public function __construct(
        private readonly EntityVersionRepositoryInterface $entityVersionRepository,
        private readonly TemplateRepositoryInterface $templateRepository,
        private readonly DocumentReviewModeResolver $documentReviewModeResolver,
        private readonly UserDirectoryRepositoryInterface $userDirectoryRepository,
    ) {}

    /**
     * Validadores que recibirá el documento al enviarse. Una lista vacía significa que se
     * publica sin revisión.
     *
     * @return list<array{reviewer_id: string, stage: int}>
     *
     * @throws ValidationException Si no se puede saber quién lo valida.
     */
    public function resolveReviewCandidatesFromTemplateVersion(Document $document): array
    {
        return $this->reviewCandidates($document) ?? throw ValidationException::withMessages([
            'reviews' => [__('validation.document.reviewers_unknown')],
        ]);
    }

    /**
     * Los de la versión de plantilla del documento. Que esa versión no tenga ninguno solo vale
     * si el documento ya se publicó así con ella; si no, decide la última publicada.
     *
     * @return list<array{reviewer_id: string, stage: int}>|null null = no se sabe.
     */
    private function reviewCandidates(Document $document): ?array
    {
        $versionId = $document->template_version_id;
        $templateId = (string) $document->template_id;
        $anchored = is_string($versionId) && $versionId !== ''
            ? $this->entityVersionRepository->findPublishedByIdForVersionable($versionId, Template::class, $templateId)
            : null;

        $candidates = $this->reviewCandidatesOf($document, $anchored);
        if ($candidates !== [] || $this->wasPublishedWithoutReview($document)) {
            return $candidates;
        }

        $latest = $this->entityVersionRepository->findLatestPublishedForEntity(Template::class, $templateId);

        return $latest === null || (string) $latest->id === $versionId ? [] : $this->reviewCandidatesOf($document, $latest);
    }

    /**
     * Los validadores guardados en esa versión y, si no se pueden leer, los que la plantilla
     * tiene ahora.
     *
     * @return list<array{reviewer_id: string, stage: int}>|null null = ni unos ni otros.
     */
    private function reviewCandidatesOf(Document $document, ?EntityVersion $templateVersion): ?array
    {
        // Solo una lista vacía significa «sin validadores», y entonces el documento se publica
        // sin revisión. Si falta o tiene filas ilegibles, es un dato dañado.
        $documentReviewers = data_get($templateVersion?->snapshot_data, 'reviewers.document_reviewers');
        $isReadable = is_array($documentReviewers) && array_all(
            $documentReviewers,
            static fn (mixed $row): bool => is_array($row) && is_string($row['user_id'] ?? null) && $row['user_id'] !== '',
        );
        if (! $isReadable) {
            Log::error('document.reviewers_snapshot_unreadable', [
                'document_id' => (string) $document->id,
                'template_version_id' => $templateVersion?->id,
            ]);

            return $this->resolveReviewCandidatesFromTemplateLiveConfig($document) ?: null;
        }

        $candidates = [];
        $fallbackStage = 1;
        foreach ($documentReviewers as $row) {
            $resolvedStage = $this->resolveDocumentReviewerStage($row['stage'] ?? null, $fallbackStage);
            $candidates[] = [
                'reviewer_id' => $row['user_id'],
                'stage' => $resolvedStage,
            ];
            $fallbackStage++;
        }

        return $candidates;
    }

    private function wasPublishedWithoutReview(Document $document): bool
    {
        $published = $this->entityVersionRepository->findLatestPublishedForEntity(Document::class, (string) $document->id);
        if ($published === null) {
            return false;
        }

        // Las publicaciones antiguas no guardan con qué versión de la plantilla se hicieron.
        $versionId = data_get($published->snapshot_data, 'document.template_version_id') ?? $document->template_version_id;

        return (string) $versionId === (string) $document->template_version_id
            && blank(data_get($published->snapshot_data, 'reviewers'));
    }

    /**
     * @return list<array{reviewer_id: string, stage: int}>
     */
    private function resolveReviewCandidatesFromTemplateLiveConfig(Document $document): array
    {
        $template = $this->templateRepository
            ->findForDocumentReviewCandidatesWithoutCatalogScope((string) $document->template_id);

        if ($template === null || $template->documentReviewers->isEmpty()) {
            return [];
        }

        $candidates = [];
        $fallbackStage = 1;
        foreach ($template->documentReviewers as $dr) {
            $candidates[] = [
                'reviewer_id' => (string) $dr->user_id,
                'stage' => $this->resolveDocumentReviewerStage($dr->stage, $fallbackStage),
            ];
            $fallbackStage++;
        }

        return $candidates;
    }

    /**
     * Etapa desde fila persistida; fallback para snapshots legacy sin `stage`.
     */
    private function resolveDocumentReviewerStage(mixed $stageValue, int $fallbackStage): int
    {
        return is_numeric($stageValue) && (int) $stageValue > 0
            ? (int) $stageValue
            : $fallbackStage;
    }

    /**
     * Pool de validadores efectivo del documento para mostrar en el wizard.
     *
     * Los `document_reviewers` se resuelven con la MISMA fuente que el envío a
     * revisión ({@see self::resolveReviewCandidatesFromTemplateVersion}): la versión
     * publicada de plantilla anclada al documento, con las mismas alternativas.
     * Así la UI muestra exactamente los validadores que se materializarán al validar,
     * sin requerir acceso de lectura a la plantilla.
     *
     * Si la plantilla no define validadores de documento pero sí revisores de plantilla,
     * se devuelven estos últimos como información (`template_fallback`): no participan en
     * la validación del documento, que se publicará directamente.
     */
    public function getDocumentReviewerPool(Document $document): ReviewerPoolDto
    {
        $reviewMode = $this->documentReviewModeResolver->resolve($document);

        $candidates = $this->reviewCandidates($document) ?? [];
        if ($candidates !== []) {
            $names = $this->userDirectoryRepository->findNamesByIds(array_column($candidates, 'reviewer_id'));

            return new ReviewerPoolDto(
                kind: 'document',
                reviewMode: $reviewMode,
                reviewers: array_map(fn (array $c) => new ReviewerCandidateDto(
                    id: $c['reviewer_id'],
                    name: $names[$c['reviewer_id']] ?? null,
                    stage: $c['stage'],
                ), $candidates),
            );
        }

        $templateReviewerIds = $this->resolveTemplateReviewerIdsFromAnchoredVersion($document);
        if ($templateReviewerIds !== []) {
            $names = $this->userDirectoryRepository->findNamesByIds($templateReviewerIds);

            return new ReviewerPoolDto(
                kind: 'template_fallback',
                reviewMode: $reviewMode,
                reviewers: array_map(fn (string $id) => new ReviewerCandidateDto(
                    id: $id,
                    name: $names[$id] ?? null,
                    stage: null,
                ), $templateReviewerIds),
            );
        }

        return new ReviewerPoolDto(
            kind: 'none',
            reviewMode: $reviewMode,
            reviewers: [],
        );
    }

    /**
     * IDs de revisores de plantilla (`template_reviewers`) del snapshot de la versión
     * publicada anclada al documento. Solo informativos para la UI.
     *
     * @return list<string>
     */
    private function resolveTemplateReviewerIdsFromAnchoredVersion(Document $document): array
    {
        $versionId = $document->template_version_id;
        if (! is_string($versionId) || $versionId === '') {
            return [];
        }

        $entityVersion = $this->entityVersionRepository->findPublishedByIdForVersionable(
            $versionId,
            Template::class,
            (string) $document->template_id,
        );

        if ($entityVersion === null || ! is_array($entityVersion->snapshot_data)) {
            return [];
        }

        $rows = data_get($entityVersion->snapshot_data, 'reviewers.template_reviewers');
        if (! is_array($rows)) {
            return [];
        }

        $ids = [];
        foreach ($rows as $row) {
            $userId = is_array($row) ? ($row['user_id'] ?? null) : null;
            if (is_string($userId) && $userId !== '') {
                $ids[] = $userId;
            }
        }

        return $ids;
    }
}
