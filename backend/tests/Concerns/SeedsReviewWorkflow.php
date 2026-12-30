<?php

declare(strict_types=1);

namespace Tests\Concerns;

use App\Models\Document;
use App\Models\DocumentBlock;
use App\Models\Process;
use App\Models\Template;
use App\Models\TemplateBlock;
use App\Models\TemplateDocumentReviewer;
use App\Models\TemplateReviewer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Plantillas y documentos para recorrer el ciclo de validación por HTTP: el envío, la
 * aprobación y la publicación los hace la API, no la siembra.
 */
trait SeedsReviewWorkflow
{
    use SeedsWorkingRevisions;

    /** Usuario con todos los permisos del catálogo: lo que se le niegue es por su relación con el recurso. */
    protected function member(): string
    {
        return $this->seedUser([
            'template.index', 'template.show', 'template.create', 'template.update', 'template.version', 'template.delete',
            'template.clone', 'template.history.view', 'template.review', 'template.assign-review',
            'document.index', 'document.show', 'document.create', 'document.update', 'document.version', 'document.delete',
            'document.clone', 'document.history.view', 'document.review',
            'block.index', 'block.show', 'block.create', 'block.update', 'block.delete', 'comment-block.create',
        ]);
    }

    /** @return list<array<string, mixed>> */
    protected function paragraph(string $text): array
    {
        return $this->tiptap($text)['content'];
    }

    /**
     * Plantilla en borrador. Cada bloque es editable y con texto salvo que se diga otra cosa.
     *
     * @param  array<string, mixed>  $attributes
     * @param  list<string>  $reviewers  Uno por etapa.
     * @param  list<string>  $documentReviewers  Uno por etapa.
     * @param  list<array<string, mixed>>  $blocks
     */
    protected function draftTemplate(string $owner, array $attributes = [], array $reviewers = [], array $documentReviewers = [], array $blocks = [[]]): string
    {
        $processId = Process::query()->value('id') ?? tap((string) Str::uuid(), fn (string $id) => Process::query()->forceCreate([
            'id' => $id, 'code' => 'PRC', 'name' => 'Proceso', 'alias' => 'proceso',
        ]));
        $id = (string) Str::uuid();
        Template::query()->forceCreate($attributes + [
            'id' => $id, 'process_id' => $processId, 'name' => 'Plantilla', 'visibility_level' => 'global',
            'created_by' => $owner, 'status' => 'draft', 'review_stages' => count($reviewers), 'review_mode' => 'parallel',
            'delivery_deadline' => now()->addMonth(), 'document_delivery_deadline' => now()->addMonths(2),
        ]);
        foreach ($blocks as $order => $block) {
            TemplateBlock::query()->forceCreate($block + [
                'id' => (string) Str::uuid(), 'template_id' => $id, 'title' => 'Bloque '.$order, 'block_state' => 'editable',
                'default_content' => $this->paragraph('Texto de la plantilla '.$order), 'sort_order' => $order,
            ]);
        }
        foreach ($reviewers as $index => $userId) {
            TemplateReviewer::query()->forceCreate(['template_id' => $id, 'user_id' => $userId, 'stage' => $index + 1, 'status' => 'pending']);
        }
        foreach ($documentReviewers as $index => $userId) {
            TemplateDocumentReviewer::query()->forceCreate(['template_id' => $id, 'user_id' => $userId, 'stage' => $index + 1]);
        }

        return $id;
    }

    /** La publica su autor. Si es compartida y no tiene quien valide, se pone él. */
    protected function publishTemplate(string $templateId, string $owner): void
    {
        if ($this->headSnapshot($templateId)['template']['visibility_level'] !== 'personal') {
            foreach ([TemplateReviewer::class, TemplateDocumentReviewer::class] as $reviewers) {
                if ($reviewers::query()->where('template_id', $templateId)->doesntExist()) {
                    $reviewers::query()->forceCreate(['template_id' => $templateId, 'user_id' => $owner, 'stage' => 1]);
                }
            }
        }

        $url = "/api/v1/templates/{$templateId}";
        $status = $this->actingAsUser($owner)->postJson("{$url}/submit-review", ['changelog' => 'Publicación'])->assertOk()->json('data.status');
        if ($status === 'in_review') {
            $this->postJson("{$url}/approve-review")->assertOk();
        }
    }

    /**
     * Plantilla publicada por su autor: compartida, con él de validador; personal, sin ninguno.
     *
     * @param  array<string, mixed>  $attributes
     * @param  list<string>  $documentReviewers
     * @param  list<array<string, mixed>>  $blocks
     */
    protected function publishedTemplate(string $owner, array $attributes = [], array $documentReviewers = [], array $blocks = [[]]): string
    {
        $id = $this->draftTemplate($owner, $attributes, documentReviewers: $documentReviewers, blocks: $blocks);
        $this->publishTemplate($id, $owner);

        return $id;
    }

    /** Documento en borrador, con todos sus bloques rellenos, sobre la última versión de la plantilla. */
    protected function draftDocument(string $templateId, string $owner): string
    {
        $id = (string) Str::uuid();
        Document::query()->forceCreate([
            'id' => $id, 'process_id' => Process::query()->value('id'), 'template_id' => $templateId,
            'template_version_id' => $this->latestVersionId($templateId), 'title' => 'Documento', 'created_by' => $owner,
            'owner_id' => $owner, 'status' => 'draft', 'delivery_deadline' => now()->addMonth()->toDateString(),
        ]);
        foreach (TemplateBlock::query()->where('template_id', $templateId)->orderBy('sort_order')->get() as $block) {
            DocumentBlock::query()->forceCreate([
                'id' => (string) Str::uuid(), 'document_id' => $id, 'template_block_id' => $block->id,
                'content' => $block->block_state === 'locked' ? $block->default_content : $this->paragraph('Escrito '.$block->sort_order),
                'is_filled' => true, 'sort_order' => $block->sort_order, 'last_edited_by' => $owner,
            ]);
        }

        return $id;
    }

    protected function submitDocument(string $documentId, string $owner): void
    {
        $this->actingAsUser($owner)
            ->postJson("/api/v1/documents/{$documentId}/submit", ['changelog' => 'Envío a validación'])
            ->assertOk();
    }

    /** Lo publica su titular: lo envía y, si es quien valida, lo aprueba. */
    protected function publishDocument(string $documentId, string $owner): void
    {
        $this->submitDocument($documentId, $owner);
        $review = DB::table('document_reviews')->where(['document_id' => $documentId, 'reviewer_id' => $owner, 'status' => 'pending'])->value('id');
        if ($review !== null) {
            $this->postJson("/api/v1/documents/{$documentId}/reviews/{$review}/approve")->assertOk();
        }
    }

    /**
     * Documento enviado a revisión.
     *
     * @param  list<string>  $reviewers  Uno por etapa.
     * @param  array<string, mixed>  $templateAttributes
     * @return array{owner: string, document: string, template: string, reviews: array<string, string>} Revisiones por validador.
     */
    protected function documentInReview(array $reviewers, string $mode = 'parallel', array $templateAttributes = []): array
    {
        $owner = $this->member();
        $template = $this->publishedTemplate($owner, $templateAttributes + ['review_mode' => $mode, 'document_review_mode' => $mode], $reviewers);
        $document = $this->draftDocument($template, $owner);
        $this->submitDocument($document, $owner);

        return [
            'owner' => $owner, 'document' => $document, 'template' => $template,
            'reviews' => DB::table('document_reviews')->where('document_id', $document)->pluck('id', 'reviewer_id')->all(),
        ];
    }

    protected function latestVersionId(string $entityId): string
    {
        return (string) DB::table('entity_versions')->where('versionable_id', $entityId)
            ->where('version_number', '>', 0)->orderByDesc('version_number')->value('id');
    }

    protected function headVersionId(string $entityId): string
    {
        return (string) DB::table('entity_versions')->where('versionable_id', $entityId)->where('version_number', 0)->value('id');
    }

    /**
     * Lo que guarda la versión de trabajo.
     *
     * @return array<string, mixed>
     */
    protected function headSnapshot(string $entityId): array
    {
        return json_decode((string) DB::table('entity_versions')->where('id', $this->headVersionId($entityId))->value('snapshot_data'), true);
    }

    /** El estado está en una columna y en el JSON de la misma fila: tienen que decir lo mismo. */
    protected function assertHeadStatus(string $expected, string $entityId): void
    {
        $snapshot = $this->headSnapshot($entityId);

        $this->assertSame($expected, DB::table('entity_versions')->where('id', $this->headVersionId($entityId))->value('status'));
        $this->assertSame($expected, ($snapshot['document'] ?? $snapshot['template'])['status']);
    }
}
