<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Events\DocumentDownloaded;
use App\Http\Controllers\Controller;
use App\Repositories\Contracts\DocumentRepositoryInterface;
use App\Services\Contracts\DocumentServiceInterface;
use App\Services\DocumentDocxExportService;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * .docx export.
 *
 * Import is intentionally client-side: the wizard's DocxBlockSplitter reads the
 * uploaded .docx in the browser (mammoth.js → HTML → blocks) and creates blocks
 * via the existing block API, so no server-side import endpoint is needed.
 *
 * Export renders the document's blocks (TipTap JSON) to HTML and packages it as
 * a .docx. Authorization is enforced via the `view` policy on the target document.
 */
final class DocumentDocxController extends Controller
{
    public function __construct(
        private readonly DocumentRepositoryInterface $documentRepository,
        private readonly DocumentServiceInterface $documentService,
        private readonly DocumentDocxExportService $docxExportService,
    ) {}

    public function export(Request $request, string $document): Response
    {
        // Resolve document via repository with access control scope applied.
        // The `user_access` global scope filters out documents the caller may not see (→ 404).
        $documentModel = $this->documentRepository->findByIdWithAccessControl($document);

        // Policy gate covers found-but-denied case (authorization check).
        $this->authorize('view', $documentModel);

        $published = $this->documentService->publishedVersionServedTo($request->user(), $documentModel);
        $export = $this->docxExportService->exportToDocx($document, $published?->snapshot_data);
        DocumentDownloaded::dispatch(
            $document,
            (string) $request->user()?->getAuthIdentifier(),
            'docx',
            $published?->id,
            $published?->version_number,
            $request->ip(),
            $request->userAgent(),
        );

        return response($export['bin'], 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'Content-Disposition' => 'attachment; filename="'.$export['filename'].'"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
