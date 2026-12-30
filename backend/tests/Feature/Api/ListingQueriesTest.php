<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\TemplateReviewer;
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
                $this->publishDocument($document, $owner);
                TemplateReviewer::query()->forceCreate(['template_id' => $template, 'user_id' => $other, 'stage' => 1, 'status' => 'approved']);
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
        $this->publishDocument($document, $owner);
        $this->postJson("/api/v1/documents/{$document}/new-version")->assertOk();
        $this->publishDocument($document, $owner);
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

    public function test_the_names_of_the_reviewers_are_read_at_once(): void
    {
        $owner = $this->member();
        $userQueries = [];
        foreach ([1, 5] as $count) {
            $reviewers = array_map(fn (): string => $this->member(), range(1, $count));
            $template = $this->draftTemplate($owner, [], $reviewers, $reviewers);
            $document = $this->draftDocument($this->publishedTemplate($owner, documentReviewers: $reviewers), $owner);
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAsUser($owner)->postJson("/api/v1/templates/{$template}/submit-review", ['changelog' => 'Envío'])->assertOk();
            $this->getJson("/api/v1/documents/{$document}/reviewers")->assertOk()
                ->assertJsonCount($count, 'data.reviewers')->assertJsonPath('data.reviewers.0.name', 'Usuario');
            $userQueries[] = count(array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $sql): bool => str_contains($sql, 'from "users"')));
            DB::disableQueryLog();
        }

        $this->assertSame($userQueries[0], $userQueries[1]);
    }

    public function test_the_history_does_not_load_the_blocks_of_every_version(): void
    {
        $owner = $this->member();
        $template = $this->publishedTemplate($owner);
        $document = $this->draftDocument($template, $owner);
        $this->publishDocument($document, $owner);
        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->getJson("/api/v1/documents/{$document}/versions")->assertOk()->assertJsonPath('data.0.author_name', 'Usuario');
        $this->getJson("/api/v1/templates/{$template}/versions")->assertOk()->assertJsonPath('data.0.author_name', 'Usuario');

        $history = array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $sql): bool => str_contains($sql, 'order by "version_number" asc'));
        DB::disableQueryLog();
        $this->assertCount(2, $history);
        array_map(fn (string $sql) => $this->assertStringContainsString("json_build_object('template'", $sql), $history);
    }
}
