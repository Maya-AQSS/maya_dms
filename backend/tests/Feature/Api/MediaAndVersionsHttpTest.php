<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\SeedsReviewWorkflow;
use Tests\TestCase;

/**
 * Imágenes subidas y versiones publicadas: lo que se sirve sin sesión y lo que no se puede tocar.
 */
final class MediaAndVersionsHttpTest extends TestCase
{
    use RefreshDatabase;
    use SeedsReviewWorkflow;

    private function image(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('imagen.png', (string) base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==',
        ));
    }

    public function test_an_uploaded_image_is_only_served_with_its_own_token(): void
    {
        Storage::fake('media');
        $response = $this->actingAsUser($this->member())->postJson('/api/v1/media', ['image' => $this->image()])->assertCreated();
        $url = collect($response->json())->flatten()->first(fn (mixed $value): bool => is_string($value) && str_contains($value, '/media/'));
        [$base, $query] = explode('?', $url);
        parse_str($query, $parameters);

        $this->assertSame($this->image()->getContent(), $this->get($url)->assertOk()->getContent());
        $this->get($base)->assertForbidden();
        $this->get($base.'?token='.strrev($parameters['token']))->assertForbidden();
        $this->get($base.'?ct=document&ci='.Str::uuid().'&token='.$parameters['token'])->assertForbidden();
    }

    public function test_images_go_only_to_what_the_user_can_edit(): void
    {
        Storage::fake('media');
        [$owner, $other] = [$this->member(), $this->member()];
        $template = $this->draftTemplate($owner);
        $document = $this->draftDocument($this->publishedTemplate($owner), $owner);
        $this->actingAsUser($owner)->postJson("/api/v1/documents/{$document}/shares", ['user_id' => $other, 'permission' => 'read'])->assertCreated();
        $upload = fn (string $user): int => $this->actingAsUser($user)
            ->postJson('/api/v1/media', ['image' => $this->image(), 'context_type' => 'document', 'context_id' => $document])->status();

        $this->assertSame(201, $upload($owner));
        $this->assertSame(403, $upload($other));

        $this->actingAsUser($owner)->postJson("/api/v1/templates/{$template}/cover-images", ['file' => $this->image()])->assertCreated();
        $this->postJson("/api/v1/templates/{$template}/cover-images", ['file' => UploadedFile::fake()->createWithContent('a.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>')])
            ->assertUnprocessable();
        $this->assertContains($this->actingAsUser($other)->postJson("/api/v1/templates/{$template}/cover-images", ['file' => $this->image()])->status(), [403, 404]);
    }

    public function test_published_versions_cannot_be_changed_or_deleted(): void
    {
        $owner = $this->member();
        $template = $this->publishedTemplate($owner);
        $document = $this->draftDocument($template, $owner);
        $this->publishDocument($document, $owner);
        [$ofTemplate, $ofDocument] = [$this->latestVersionId($template), $this->latestVersionId($document)];

        foreach (['PUT', 'PATCH', 'DELETE'] as $method) {
            $this->json($method, "/api/v1/template-versions/{$ofTemplate}")->assertForbidden();
        }
        $this->putJson("/api/v1/documents/{$document}/versions/{$ofDocument}")->assertForbidden();
        // Descartar solo vale para el borrador, nunca para una versión publicada.
        $this->postJson("/api/v1/documents/{$document}/new-version")->assertOk();
        $this->deleteJson("/api/v1/documents/{$document}/versions/{$ofDocument}")->assertUnprocessable();

        $this->assertDatabaseHas('entity_versions', ['id' => $ofTemplate]);
        $this->assertDatabaseHas('entity_versions', ['id' => $ofDocument]);
    }
}
