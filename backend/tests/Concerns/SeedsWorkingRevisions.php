<?php

declare(strict_types=1);

namespace Tests\Concerns;

use App\Models\Document;
use App\Models\DocumentBlock;
use App\Models\EntityVersion;
use App\Models\Process;
use App\Models\Template;
use App\Models\TemplateBlock;
use Illuminate\Process\PendingProcess;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process as ProcessFacade;
use Illuminate\Support\Str;
use Maya\Auth\Middleware\JwtMiddleware;

/**
 * Plantillas y documentos con una versión publicada y una copia de trabajo distinta,
 * para comprobar qué texto recibe cada usuario. La identidad se inyecta sin pasar por
 * el JWT; los permisos y las políticas son los reales.
 */
trait SeedsWorkingRevisions
{
    protected const DRAFT = 'TEXTO-DEL-BORRADOR';

    protected const PUBLISHED = 'TEXTO-PUBLICADO';

    private string $actorId = '';

    protected function setUpSeedsWorkingRevisions(): void
    {
        $this->withoutMiddleware([JwtMiddleware::class]);
        $this->app['events']->listen(RouteMatched::class, function (RouteMatched $event): void {
            $event->request->attributes->set('jwt_user', ['id' => $this->actorId, 'sub' => $this->actorId]);
        });
    }

    /** @param list<string> $permissions */
    protected function seedUser(array $permissions = []): string
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => 'Usuario', 'email' => $id.'@test.local', 'is_active' => true]);
        foreach (['dms.login', ...$permissions] as $slug) {
            DB::table('user_resolved_permissions')->insert(['user_id' => $id, 'permission_slug' => $slug]);
        }

        return $id;
    }

    protected function actingAsUser(string $userId): static
    {
        $this->actorId = $userId;
        $this->app['auth']->forgetGuards();

        return $this;
    }

    /** @return array<string, mixed> */
    protected function tiptap(string $text): array
    {
        return ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]]]];
    }

    /**
     * Plantilla global con un bloque: `PUBLISHED` en la versión 1 y `DRAFT` en la plantilla viva.
     *
     * @param  array<string, mixed>  $publishedBlock  Cambios en el bloque de la versión 1.
     * @param  list<string>  $documentReviewers
     * @return array{template: string, block: string, version: string}
     */
    protected function seedTemplate(string $creatorId, string $status = 'published', array $publishedBlock = [], array $documentReviewers = []): array
    {
        $processId = Process::query()->value('id') ?? tap((string) Str::uuid(), fn (string $id) => Process::query()->forceCreate([
            'id' => $id, 'code' => 'PRC', 'name' => 'Proceso', 'alias' => 'proceso',
        ]));
        $templateId = (string) Str::uuid();
        $blockId = (string) Str::uuid();
        Template::query()->forceCreate([
            'id' => $templateId, 'process_id' => $processId, 'name' => 'Plantilla '.self::DRAFT, 'visibility_level' => 'global',
            'created_by' => $creatorId, 'status' => $status, 'review_stages' => 1, 'review_mode' => 'parallel',
        ]);
        TemplateBlock::query()->forceCreate([
            'id' => $blockId, 'template_id' => $templateId, 'block_type' => 'content', 'title' => 'Bloque',
            'default_content' => $this->tiptap(self::DRAFT), 'block_state' => 'editable', 'sort_order' => 1,
        ]);
        $versionId = $this->seedPublishedVersion(Template::class, $templateId, $creatorId, [
            'template' => ['name' => 'Plantilla publicada', 'status' => 'published', 'visibility_level' => 'global', 'created_by' => $creatorId],
            'blocks' => [$publishedBlock + [
                'id' => $blockId, 'block_type' => 'content', 'title' => 'Bloque', 'default_content' => $this->tiptap(self::PUBLISHED),
                'block_state' => 'editable', 'sort_order' => 1, 'page_break_after' => false, 'theme_id' => null, 'apply_theme' => true,
            ]],
            'reviewers' => [
                'template_reviewers' => [],
                'document_reviewers' => array_map(fn (string $id): array => ['user_id' => $id, 'stage' => 1], $documentReviewers),
            ],
        ]);

        return ['template' => $templateId, 'block' => $blockId, 'version' => $versionId];
    }

    /**
     * Documento con `DRAFT` en la copia de trabajo y, si se publica, `PUBLISHED` en la versión 1.
     *
     * @param  array<string, mixed>  $templateBlock  Cambios en el bloque de la versión 1 de su plantilla.
     * @param  list<string>  $reviewers  Quiénes lo validan, según esa versión.
     * @return array{document: string, block: string, version: string|null, template: array{template: string, block: string, version: string}}
     */
    protected function seedDocument(string $ownerId, string $status, bool $published = true, array $templateBlock = [], array $reviewers = []): array
    {
        $template = $this->seedTemplate($ownerId, publishedBlock: $templateBlock, documentReviewers: $reviewers);
        $documentId = (string) Str::uuid();
        $blockId = (string) Str::uuid();
        Document::query()->forceCreate([
            'id' => $documentId, 'process_id' => Process::query()->value('id'), 'template_id' => $template['template'],
            'template_version_id' => $template['version'], 'title' => 'Título '.self::DRAFT,
            'created_by' => $ownerId, 'owner_id' => $ownerId, 'status' => $status,
        ]);
        DocumentBlock::query()->forceCreate([
            'id' => $blockId, 'document_id' => $documentId, 'template_block_id' => $template['block'],
            'content' => $this->tiptap(self::DRAFT)['content'], 'is_filled' => true, 'sort_order' => 1,
        ]);
        $versionId = ! $published ? null : $this->seedPublishedVersion(Document::class, $documentId, $ownerId, [
            'document' => [
                'title' => 'Título publicado', 'status' => 'published', 'created_by' => $ownerId, 'owner_id' => $ownerId,
                'template_version_id' => $template['version'],
            ],
            'blocks' => [[
                'id' => $blockId, 'template_block_id' => $template['block'], 'content' => $this->tiptap(self::PUBLISHED)['content'],
                'is_filled' => true, 'sort_order' => 1,
            ]],
        ]);

        return ['document' => $documentId, 'block' => $blockId, 'version' => $versionId, 'template' => $template];
    }

    /** @param array<string, mixed> $snapshot */
    protected function seedPublishedVersion(string $type, string $id, string $userId, array $snapshot, int $number = 1): string
    {
        $versionId = (string) Str::uuid();
        EntityVersion::query()->forceCreate([
            'id' => $versionId, 'versionable_type' => $type, 'versionable_id' => $id, 'version_number' => $number,
            'status' => 'published', 'snapshot_data' => $snapshot, 'is_snapshot_immutable' => true, 'changelog' => 'v'.$number,
            'created_by' => $userId, 'published_by' => $userId, 'published_at' => now(),
        ]);

        return $versionId;
    }

    /**
     * Todo lo que recibe el usuario por esa ruta: de un PDF, el HTML que se convierte; de un
     * DOCX, el texto del documento.
     */
    protected function bodyFor(string $userId, string $uri): string
    {
        $pdfHtml = '';
        ProcessFacade::fake(function (PendingProcess $process) use (&$pdfHtml) {
            $pdfHtml = (string) stream_get_contents($process->input, offset: 0);

            return ProcessFacade::result(output: '%PDF-1.7');
        });
        $response = $this->actingAsUser($userId)->get('/api/v1/'.$uri, ['Accept' => 'application/json'])->assertOk();

        if (str_ends_with($uri, '.docx')) {
            return $response->headers->get('Content-Disposition').$this->docxEntry((string) $response->getContent(), 'word/document.xml');
        }

        // Sin escapes: el texto con tildes se busca tal cual.
        $json = json_decode((string) $response->getContent(), true);

        return $response->headers->get('Content-Disposition').$pdfHtml
            .($json === null ? $response->getContent() : json_encode($json, JSON_UNESCAPED_UNICODE));
    }

    protected function docxEntry(string $docx, string $entry): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'docx');
        file_put_contents($path, $docx);
        try {
            $zip = new \ZipArchive;
            $zip->open($path);

            return (string) $zip->getFromName($entry);
        } finally {
            unlink($path);
        }
    }
}
