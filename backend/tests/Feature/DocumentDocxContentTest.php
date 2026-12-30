<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Document;
use App\Models\DocumentBlock;
use App\Services\MediaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Maya\Editor\Support\PhpWordHtml;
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

    public function test_ordinary_content_reaches_the_file(): void
    {
        if (! class_exists(PhpWordHtml::class)) {
            $this->markTestSkipped('Lo arregla shared-editor-laravel 0.24; con la 0.23, un salto de línea da un 500.');
        }
        $text = fn (string $text): array => ['type' => 'text', 'text' => $text];
        $paragraph = fn (array ...$nodes): array => ['type' => 'paragraph', 'content' => $nodes];
        $task = fn (string $label, bool $checked): array => ['type' => 'taskItem', 'attrs' => ['checked' => $checked], 'content' => [$paragraph($text($label))]];
        $owner = $this->seedUser();

        foreach ([
            'salto de línea' => [[$paragraph($text('Antes'), ['type' => 'hardBreak'], $text('Después'))], ['Antes', 'Después']],
            'regla horizontal' => [[$paragraph($text('Antes')), ['type' => 'horizontalRule'], $paragraph($text('Después'))], ['Antes', 'Después']],
            'casillas' => [[['type' => 'taskList', 'content' => [$task('Hecha', true), $task('Pendiente', false)]]], ['Hecha', 'Pendiente']],
            'caracteres de control' => [[$paragraph($text("Antes\u{000B}\u{0001}Después\u{FFFE}"))], ['Antes', 'Después']],
            'signos' => [[$paragraph($text('Tom & Jerry <b> "ñ" 1 < 2'))], ['Tom &amp; Jerry &lt;b&gt;', 'ñ']],
        ] as $case => [$content, $expected]) {
            $doc = $this->seedDocument($owner, 'draft');
            DocumentBlock::query()->findOrFail($doc['block'])->update(['content' => $content]);

            $response = $this->actingAsUser($owner)->get("/api/v1/documents/{$doc['document']}/export.docx");

            $this->assertSame(200, $response->status(), $case);
            $xml = $this->docxEntry((string) $response->getContent(), 'word/document.xml');
            $this->assertTrue((new \DOMDocument)->loadXML($xml), $case);
            foreach ($expected as $part) {
                $this->assertStringContainsString($part, $xml, $case);
            }
        }
    }
}
