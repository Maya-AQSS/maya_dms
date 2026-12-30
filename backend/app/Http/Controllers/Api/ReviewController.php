<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Concerns\ValidatesOptionalProcessContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\Documents\ApproveDocumentReviewRequest;
use App\Http\Requests\Documents\RejectDocumentReviewRequest;
use App\Http\Resources\DocumentResource;
use App\Http\Resources\DocumentReviewResource;
use App\Services\Contracts\DocumentServiceInterface;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class ReviewController extends Controller
{
    use ValidatesOptionalProcessContext;

    public function __construct(
        private readonly DocumentServiceInterface $documentService,
    ) {}

    /**
     * Listar revisiones de un documento. Las de una copia de trabajo (con sus motivos de
     * rechazo) solo las ve quien ve esa copia.
     */
    public function index(Request $request, string $documentId): AnonymousResourceCollection
    {
        $document = $this->documentService->findModelOrFail($documentId);
        $this->authorize('view', $document);
        $this->assertOptionalProcessContextMatches((string) $document->process_id);

        $reviews = $request->user()->can('viewWorkingCopy', $document)
            ? $this->documentService->listReviews($document->id)
            : collect();

        return DocumentReviewResource::collection($reviews);
    }

    /**
     * Aprobar revisión de un documento.
     */
    public function approve(ApproveDocumentReviewRequest $request, string $documentId, string $reviewId): DocumentResource
    {
        $document = $this->documentService->findModelOrFail($documentId);
        $this->authorize('review', $document);
        $this->assertOptionalProcessContextMatches((string) $document->process_id);

        $actorId = (string) $request->user()->getAuthIdentifier();
        $updated = $this->documentService->approveReview(
            $document->id,
            $reviewId,
            $actorId,
            $request->validated('changelog'),
        );

        return new DocumentResource($updated);
    }

    /**
     * Rechazar revisión de un documento.
     */
    public function reject(RejectDocumentReviewRequest $request, string $documentId, string $reviewId): DocumentResource
    {
        $document = $this->documentService->findModelOrFail($documentId);
        $this->authorize('review', $document);
        $this->assertOptionalProcessContextMatches((string) $document->process_id);

        $actorId = (string) $request->user()->getAuthIdentifier();
        $updated = $this->documentService->rejectReview(
            $document->id,
            $reviewId,
            $actorId,
            $request->validated('rejection_reason'),
        );

        return new DocumentResource($updated);
    }
}
