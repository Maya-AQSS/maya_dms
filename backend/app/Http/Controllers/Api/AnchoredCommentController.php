<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Exceptions\ResourceNotFoundException;
use App\Http\Controllers\Controller;
use App\Http\Requests\AnchoredCommentRequest;
use App\Http\Resources\AnchoredCommentResource;
use App\Repositories\Resolvers\PolymorphicResourceResolver;
use App\Services\Contracts\AnchoredCommentServiceInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Manages anchored comments — comments pinned to a TipTap position range.
 *
 * Authorization model: the route binds `{resource_type}` (string key
 * resolved via morph_map) and `{resource_id}` (UUID). EVERY mutation
 * resolves the actual model and calls `$this->authorize('update',
 * $resource)` so anchored comments inherit the resource's policy.
 *
 * Read operations require `view` on the resource. There is no way to
 * see anchored comments on a resource you cannot view.
 */
final class AnchoredCommentController extends Controller
{
    public function __construct(
        private readonly AnchoredCommentServiceInterface $anchoredCommentService,
        private readonly PolymorphicResourceResolver $resourceResolver,
    ) {}

    public function index(Request $request, string $resourceType, string $resourceId): JsonResponse
    {
        $resource = $this->resolveAndAuthorize($resourceType, $resourceId, 'view');

        // Cada ancla lleva el texto comentado de la copia de trabajo.
        $anchors = $request->user()->can('viewWorkingCopy', $resource)
            ? $this->anchoredCommentService->listForResource($resourceType, (string) $resource->getKey())
            : [];

        return response()->json(['data' => array_map(fn ($dto) => new AnchoredCommentResource($dto), $anchors)]);
    }

    public function store(
        AnchoredCommentRequest $request,
        string $resourceType,
        string $resourceId,
    ): JsonResponse {
        $resource = $this->resolveAndAuthorize($resourceType, $resourceId, 'update');

        $anchor = $this->anchoredCommentService->createForResource(
            $resourceType,
            (string) $resource->getKey(),
            $request->validated('comment_id'),
            $request->validated('anchor_from'),
            $request->validated('anchor_to'),
            $request->validated('anchor_text_snapshot'),
        );

        return response()->json(['data' => new AnchoredCommentResource($anchor)], 201);
    }

    public function update(
        AnchoredCommentRequest $request,
        string $resourceType,
        string $resourceId,
        string $anchorId,
    ): JsonResponse {
        $resource = $this->resolveAndAuthorize($resourceType, $resourceId, 'update');

        // Verify the anchor belongs to this resource
        $anchor = $this->anchoredCommentService->getForResource($resourceType, (string) $resource->getKey(), $anchorId);
        if ($anchor === null) {
            throw new NotFoundHttpException;
        }

        $updated = $this->anchoredCommentService->updateAnchor(
            $anchorId,
            $request->validated('anchor_from'),
            $request->validated('anchor_to'),
            $request->validated('anchor_text_snapshot'),
        );

        return response()->json(['data' => new AnchoredCommentResource($updated)]);
    }

    public function destroy(
        Request $request,
        string $resourceType,
        string $resourceId,
        string $anchorId,
    ): JsonResponse {
        $resource = $this->resolveAndAuthorize($resourceType, $resourceId, 'update');

        // Verify the anchor belongs to this resource
        $anchor = $this->anchoredCommentService->getForResource($resourceType, (string) $resource->getKey(), $anchorId);
        if ($anchor === null) {
            throw new NotFoundHttpException;
        }

        $this->anchoredCommentService->deleteAnchor($anchorId);

        return response()->json(null, 204);
    }

    private function resolveAndAuthorize(string $resourceType, string $resourceId, string $ability): Model
    {
        try {
            $resource = $this->resourceResolver->resolve($resourceType, $resourceId);
        } catch (ResourceNotFoundException|ModelNotFoundException) {
            throw new NotFoundHttpException;
        }

        $this->authorize($ability, $resource);

        return $resource;
    }
}
