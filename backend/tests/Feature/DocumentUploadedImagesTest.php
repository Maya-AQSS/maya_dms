<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\DocumentBlock;
use App\Services\MediaService;
use App\Support\MediaBaseUrls;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\SeedsWorkingRevisions;
use Tests\TestCase;

/**
 * Las imágenes que los usuarios suben a un bloque salen en la vista previa, en el PDF y
 * en el DOCX, también las guardadas cuando la API tenía otra dirección.
 */
final class DocumentUploadedImagesTest extends TestCase
{
    use RefreshDatabase;
    use SeedsWorkingRevisions;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    /** @return array<string, array{string}> */
    public static function addresses(): array
    {
        return [
            'la actual' => ['http://localhost'],
            'la actual con el otro esquema' => ['https://localhost'],
            'una anterior' => ['https://dms-api.antes.test'],
        ];
    }

    #[DataProvider('addresses')]
    public function test_an_uploaded_image_is_shown_in_every_output(string $root): void
    {
        config(['media.previous_app_urls' => ['https://dms-api.antes.test/']]);
        Storage::fake('media');
        $owner = $this->seedUser();
        $doc = $this->seedDocument($owner, 'draft');
        $file = UploadedFile::fake()->createWithContent('a.png', (string) base64_decode(self::PNG));
        $url = str_replace('http://localhost', $root, app(MediaService::class)->store($file, 'document', $doc['document'])->url);
        DocumentBlock::query()->findOrFail($doc['block'])->update(['content' => [['type' => 'image', 'attrs' => ['src' => $url, 'alt' => 'foto']]]]);

        $this->assertStringContainsString('<img src="'.e($url).'"', $this->bodyFor($owner, "documents/{$doc['document']}/preview"));
        $this->assertStringContainsString('<img src="data:image/png;base64,'.self::PNG.'"', $this->bodyFor($owner, "documents/{$doc['document']}/pdf"));

        $docx = (string) $this->actingAsUser($owner)->get("/api/v1/documents/{$doc['document']}/export.docx")->assertOk()->getContent();
        $this->assertSame(base64_decode(self::PNG), $this->docxEntry($docx, 'word/media/section_image1.png'));
    }

    public function test_only_the_media_route_of_this_api_is_allowed(): void
    {
        config(['media.previous_app_urls' => []]);

        $this->assertSame(['https://localhost/api/v1/media', 'http://localhost/api/v1/media'], MediaBaseUrls::all());
    }
}
