<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Document;
use App\Models\DocumentBlock;
use App\Services\MediaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\SeedsWorkingRevisions;
use Tests\TestCase;

final class DocumentDocxContentTest extends TestCase
{
    use RefreshDatabase;
    use SeedsWorkingRevisions;

    public function test_file_name_cannot_add_header_parameters(): void
    {
        $owner = $this->seedUser();
        $id = $this->seedDocument($owner, 'draft')['document'];
        $head = Document::query()->withoutGlobalScopes()->findOrFail($id)->headVersion;
        $head->update(['snapshot_data' => array_replace_recursive($head->snapshot_data, ['document' => ['title' => 'Informe"; filename*=x']])]);

        $header = $this->actingAsUser($owner)->get("/api/v1/documents/{$id}/export.docx")->assertOk()->headers->get('Content-Disposition');

        $this->assertSame('attachment; filename="Informe___filename__x.docx"', $header);
    }

    public function test_only_the_images_uploaded_to_the_app_are_embedded(): void
    {
        Storage::fake('media');
        $png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
        $owner = $this->seedUser();
        $doc = $this->seedDocument($owner, 'draft');
        $own = app(MediaService::class)->store(UploadedFile::fake()->createWithContent('a.png', $png), 'document', $doc['document'])->url;
        $onServer = (string) tempnam(sys_get_temp_dir(), 'img');
        file_put_contents($onServer, $png);
        $image = fn (string $src, string $alt): array => ['type' => 'image', 'attrs' => ['src' => $src, 'alt' => $alt]];
        DocumentBlock::query()->findOrFail($doc['block'])->update(['content' => [
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Texto del bloque']]],
            $image($own, 'propia'),
            $image($onServer, 'fichero del servidor'),
            $image('https://ejemplo.test/a.png', 'de otra web'),
        ]]);

        $docx = (string) $this->actingAsUser($owner)->get("/api/v1/documents/{$doc['document']}/export.docx")->assertOk()->getContent();
        unlink($onServer);

        $xml = $this->docxEntry($docx, 'word/document.xml');
        $this->assertStringContainsString('Texto del bloque', $xml);
        $this->assertSame(1, preg_match_all('/<v:imagedata|<pic:pic/', $xml));
        $this->assertSame($png, $this->docxEntry($docx, 'word/media/section_image1.png'));
        $this->assertStringContainsString('de otra web', $xml);
    }
}
