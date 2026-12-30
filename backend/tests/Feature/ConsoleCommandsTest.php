<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\DocumentBlock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Tests\Concerns\SeedsReviewWorkflow;
use Tests\TestCase;

/**
 * Los comandos que se lanzan a mano: que existen con ese nombre y que hacen lo que dicen.
 */
final class ConsoleCommandsTest extends TestCase
{
    use RefreshDatabase;
    use SeedsReviewWorkflow;

    public function test_repairing_markdown_only_writes_without_dry_run(): void
    {
        $owner = $this->member();
        $document = $this->draftDocument($this->publishedTemplate($owner), $owner);
        $block = DocumentBlock::query()->where('document_id', $document)->firstOrFail();
        $block->update(['content' => $this->paragraph('# Un título')]);
        $types = fn (): array => array_column($block->refresh()->content, 'type');

        $this->artisan('blocks:repair-markdown', ['--dry-run' => true])->expectsOutputToContain('no se escribirá nada')->assertSuccessful();
        $this->assertSame(['paragraph'], $types());

        $this->artisan('blocks:repair-markdown')->assertSuccessful();
        $this->assertSame(['heading'], $types());
        $this->assertStringNotContainsString('#', json_encode($block->content));
    }

    public function test_seeding_reviews_only_touches_the_chosen_reviewer(): void
    {
        $reviewer = $this->member();
        ['document' => $document] = $this->documentInReview([$reviewer]);
        $recipient = (string) Str::uuid();

        $this->artisan('notifications:seed-rule-data', ['--recipient' => $recipient])->assertSuccessful();

        $this->assertSame([$recipient, $reviewer], DB::table('document_reviews')->where('document_id', $document)
            ->orderByRaw('reviewer_id = ? desc', [$recipient])->pluck('reviewer_id')->all());
        $this->app['env'] = 'production';
        $this->artisan('notifications:seed-rule-data', ['--recipient' => $recipient])->assertFailed();
    }

    public function test_the_sample_pdf_fails_when_weasyprint_fails(): void
    {
        Process::fake(['*' => Process::result(errorOutput: 'sin weasyprint', exitCode: 1)]);

        $this->artisan('pdf:poc', ['--out' => 'poc/prueba.pdf'])->expectsOutputToContain('sin weasyprint')->assertFailed();
    }

    /** Con una conexión que no existe, el worker no arranca. */
    public function test_the_example_environment_uses_a_queue_that_exists(): void
    {
        preg_match('/^QUEUE_CONNECTION=(\S+)$/m', (string) file_get_contents(base_path('.env.example')), $match);

        $this->assertSame('database', $match[1]);
        $this->assertArrayHasKey($match[1], config('queue.connections'));
        $this->assertArrayHasKey('redis', config('queue.connections'));
    }
}
