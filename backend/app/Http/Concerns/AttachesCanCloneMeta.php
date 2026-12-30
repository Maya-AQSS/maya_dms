<?php

declare(strict_types=1);

namespace App\Http\Concerns;

use App\Models\Document;
use App\Models\Template;
use App\Services\Contracts\DocumentServiceInterface;
use App\Services\Contracts\TemplateServiceInterface;
use App\Support\KnownAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * Adjunta capacidades de UI derivadas de policy (`can_clone`, `can_view_history`,
 * `can_create_new_version`) antes de serializar Resources.
 */
trait AttachesCanCloneMeta
{
    /**
     * @param  Document|Template|Collection<int, Document|Template>  $resources
     */
    protected function attachCanCloneMeta(Document|Template|Collection $resources, Request $request): void
    {
        $user = $request->user();
        if ($user === null) {
            return;
        }

        $gate = Gate::forUser($user);
        $attach = function (Document|Template $resource, ?KnownAccess $known = null) use ($gate): void {
            $resource->presentation()->canClone = $gate->allows('clone', [$resource, $known]);
            $resource->presentation()->canViewHistory = $gate->allows('viewHistory', [$resource, $known]);
            $resource->presentation()->canCreateNewVersion =
                ($known?->isPublished ?? $this->resourceHasPublishedSnapshot($resource))
                    && $gate->allows('attemptStartRevision', [$resource, $known])
                    && ! $gate->allows('discard', $resource);
        };

        if ($resources instanceof Document || $resources instanceof Template) {
            $attach($resources);

            return;
        }

        if ($resources->isEmpty()) {
            return;
        }

        $known = $gate->getPolicyFor($resources->first())->knownAccess($user, $resources);
        foreach ($resources as $resource) {
            $attach($resource, $known[(string) $resource->getKey()]);
        }
    }

    private function resourceHasPublishedSnapshot(Document|Template $resource): bool
    {
        $publishedId = $resource->presentation()->latestPublishedVersionId;
        if (is_string($publishedId) && $publishedId !== '') {
            return true;
        }

        $id = (string) $resource->getKey();
        if ($id === '') {
            return false;
        }

        if ($resource instanceof Template) {
            return app(TemplateServiceInterface::class)->hasPublishedSnapshot($id);
        }

        return app(DocumentServiceInterface::class)->hasPublishedSnapshot($id);
    }
}
