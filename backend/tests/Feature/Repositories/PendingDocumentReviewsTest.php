<?php

declare(strict_types=1);

use App\DTOs\Notifications\PendingReviewerLoadDto;
use App\Models\Document;
use App\Models\DocumentReview;
use App\Models\Template;
use App\Repositories\Contracts\DocumentRepositoryInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

/*
 * El aviso «Tienes N documentos pendientes de validar» y la bandeja de validación tienen que
 * dar el mismo número: cada caso comprueba las dos consultas sobre los mismos datos.
 */

beforeEach(function () {
    $this->documents = app(DocumentRepositoryInterface::class);

    $this->templateId = (string) Str::uuid();
    Template::query()->forceCreate([
        'id' => $this->templateId,
        'name' => 'Plantilla ancla',
        'visibility_level' => 'personal',
        'created_by' => 'owner-1',
        'status' => 'published',
        'review_stages' => 0,
        'review_mode' => 'parallel',
    ]);
});

/** @param array<string, int> $stagesByReviewer Revisor => etapa; todas las revisiones nacen pendientes. */
function documentWithPendingReviews(
    array $stagesByReviewer,
    string $reviewMode = 'parallel',
    string $status = 'in_review',
): Document {
    $document = Document::query()->forceCreate([
        'id' => (string) Str::uuid(),
        'template_id' => test()->templateId,
        'title' => 'Documento',
        'created_by' => 'owner-1',
        'owner_id' => 'owner-1',
        'status' => $status,
        'delivery_deadline' => null,
    ]);
    // El modo se congela en la cabecera al enviar a revisión, no al crear el documento.
    $document = test()->documents->mergeHeadWorkingCopy($document, ['review_mode' => $reviewMode]);

    foreach ($stagesByReviewer as $reviewerId => $stage) {
        DocumentReview::query()->forceCreate([
            'id' => (string) Str::uuid(),
            'document_id' => $document->id,
            'reviewer_id' => $reviewerId,
            'stage' => $stage,
            'status' => 'pending',
        ]);
    }

    return $document;
}

/** @return list<string> */
function inboxDocumentIds(string $reviewerId): array
{
    return test()->documents->listPendingDocumentReviewInboxForUser($reviewerId)
        ->pluck('document_id')
        ->sort()
        ->values()
        ->all();
}

/** @return array<string, int> Revisor => pendientes, solo quienes superan el umbral. */
function pendingCountsAbove(int $threshold): array
{
    return collect(test()->documents->reviewersWithPendingReviewsAbove($threshold))
        ->mapWithKeys(static fn (PendingReviewerLoadDto $dto): array => [$dto->reviewerId => $dto->pendingCount])
        ->sortKeys()
        ->all();
}

it('leaves out the pending reviews of deleted documents', function () {
    $active = documentWithPendingReviews(['reviewer-1' => 1]);
    $deleted = documentWithPendingReviews(['reviewer-1' => 1, 'reviewer-2' => 1]);

    $this->documents->delete($deleted);

    // El borrado es lógico: las filas de document_reviews siguen ahí.
    expect(DocumentReview::query()->where('document_id', $deleted->id)->count())->toBe(2)
        ->and(inboxDocumentIds('reviewer-1'))->toBe([(string) $active->id])
        ->and(inboxDocumentIds('reviewer-2'))->toBe([])
        ->and(pendingCountsAbove(0))->toBe(['reviewer-1' => 1]);
});

it('only takes the lowest pending stage of a sequential document', function () {
    $document = documentWithPendingReviews(
        ['reviewer-1' => 1, 'reviewer-2' => 2, 'reviewer-3' => 2],
        'sequential',
    );

    expect(inboxDocumentIds('reviewer-1'))->toBe([(string) $document->id])
        ->and(inboxDocumentIds('reviewer-2'))->toBe([])
        ->and(pendingCountsAbove(0))->toBe(['reviewer-1' => 1]);

    $firstReview = DocumentReview::query()->where('reviewer_id', 'reviewer-1')->sole();
    $this->documents->approveReview((string) $firstReview->id);

    expect(inboxDocumentIds('reviewer-1'))->toBe([])
        ->and(inboxDocumentIds('reviewer-2'))->toBe([(string) $document->id])
        ->and(pendingCountsAbove(0))->toBe(['reviewer-2' => 1, 'reviewer-3' => 1]);
});

it('takes every pending stage of a parallel document', function () {
    $document = documentWithPendingReviews(
        ['reviewer-1' => 1, 'reviewer-2' => 2],
        'parallel',
    );

    expect(inboxDocumentIds('reviewer-1'))->toBe([(string) $document->id])
        ->and(inboxDocumentIds('reviewer-2'))->toBe([(string) $document->id])
        ->and(pendingCountsAbove(0))->toBe(['reviewer-1' => 1, 'reviewer-2' => 1]);
});

it('leaves out documents that are not in review', function () {
    documentWithPendingReviews(['reviewer-1' => 1], status: 'draft');

    expect(inboxDocumentIds('reviewer-1'))->toBe([])
        ->and(pendingCountsAbove(0))->toBe([]);
});

it('applies the threshold to the documents of the inbox', function () {
    foreach (range(1, 2) as $ignored) {
        documentWithPendingReviews(['reviewer-over' => 1, 'reviewer-within' => 1]);
    }
    documentWithPendingReviews(['reviewer-over' => 1]);
    // Sin el filtro de documento, esta tercera fila pondría a reviewer-within por encima del umbral.
    $this->documents->delete(documentWithPendingReviews(['reviewer-within' => 1]));

    expect(pendingCountsAbove(2))->toBe(['reviewer-over' => 3])
        ->and(inboxDocumentIds('reviewer-over'))->toHaveCount(3)
        ->and(inboxDocumentIds('reviewer-within'))->toHaveCount(2);
});
