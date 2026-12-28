<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\SeedsReviewWorkflow;
use Tests\TestCase;

/**
 * Un listado hace las mismas consultas tenga las filas que tenga.
 */
final class ListingQueriesTest extends TestCase
{
    use RefreshDatabase;
    use SeedsReviewWorkflow;

    /** @return array<string, array{string, bool}> */
    public static function listings(): array
    {
        return [
            'plantillas propias' => ['templates', true], 'plantillas ajenas' => ['templates', false],
            'documentos propios' => ['documents', true], 'documentos ajenos' => ['documents', false],
        ];
    }

    #[DataProvider('listings')]
    public function test_the_queries_do_not_grow_with_the_rows(string $listing, bool $own): void
    {
        [$owner, $other] = [$this->member(), $this->member()];
        $viewer = $own ? $owner : $other;
        $queries = [];
        foreach ([2, 8] as $rows) {
            while (DB::table('documents')->count() < $rows) {
                // Unas publicadas y otras con una versión nueva abierta, que piden más comprobaciones.
                $template = $this->publishedTemplate($owner);
                $document = $this->draftDocument($template, $owner);
                $this->submitDocument($document, $owner);
                if (DB::table('documents')->count() % 2 === 0) {
                    $this->postJson("/api/v1/documents/{$document}/new-version")->assertOk();
                    $this->postJson("/api/v1/templates/{$template}/new-version")->assertOk();
                }
            }
            $this->actingAsUser($viewer)->getJson("/api/v1/{$listing}?per_page=50")->assertOk();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson("/api/v1/{$listing}?per_page=50")->assertOk()->assertJsonCount($rows, 'data');
            $queries[$rows] = array_column(DB::getQueryLog(), 'query');
            DB::disableQueryLog();
        }

        $this->assertCount(count($queries[2]), $queries[8], collect($queries[8])->countBy()->sortDesc()->map(fn (int $n, string $sql): string => "{$n}x {$sql}")->first());
    }

    public function test_the_version_and_dates_are_the_same_in_the_list_and_in_the_document(): void
    {
        [$owner, $reader] = [$this->member(), $this->member()];
        $document = $this->draftDocument($this->publishedTemplate($owner), $owner);
        $this->submitDocument($document, $owner);
        $this->postJson("/api/v1/documents/{$document}/new-version")->assertOk();
        $this->submitDocument($document, $owner);
        $fields = fn (string $user): array => array_map(
            fn (array $data): array => array_intersect_key($data, array_flip(['status', 'current_version', 'submitted_at', 'published_at'])),
            [$this->actingAsUser($user)->getJson("/api/v1/documents/{$document}")->json('data'), $this->getJson('/api/v1/documents')->json('data.0')],
        );

        [$detail, $row] = $fields($owner);
        $this->assertSame($detail, $row);
        $this->assertSame(2, $detail['current_version']);
        $this->assertNotNull($detail['published_at']);

        // Con otra versión abierta, el titular ve su borrador y el resto, la publicada.
        $this->actingAsUser($owner)->postJson("/api/v1/documents/{$document}/new-version")->assertOk();
        $this->assertSame([$detail, $detail], $fields($reader));
        $this->assertNull($fields($owner)[0]['published_at']);
    }
}
