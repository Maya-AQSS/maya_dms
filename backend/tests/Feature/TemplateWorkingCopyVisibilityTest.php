<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Template;
use App\Models\TemplateBlock;
use App\Models\TemplateReviewer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\SeedsWorkingRevisions;
use Tests\TestCase;

/**
 * Quién recibe la copia de trabajo de una plantilla y quién solo lo publicado, en todas
 * las salidas. La regla está en TemplatePolicy::viewWorkingCopy().
 */
final class TemplateWorkingCopyVisibilityTest extends TestCase
{
    use RefreshDatabase;
    use SeedsWorkingRevisions;

    private const READER = ['template.index', 'template.show', 'template.history.view', 'block.index', 'block.show'];

    /** @return array{template: string, block: string, version: string} */
    private function seedRevision(string $creator, string $status): array
    {
        $seeded = $this->seedTemplate($creator, $status);
        Template::query()->withoutGlobalScopes()->findOrFail($seeded['template'])->headVersion->update([
            'changelog' => 'Envío '.self::DRAFT,
            'change_set' => [['cycle' => 1, 'blocks' => [['default_content' => $this->tiptap(self::DRAFT)]]]],
        ]);

        return $seeded;
    }

    /**
     * @param  array{template: string, block: string, version: string}  $seeded
     * @return list<string>
     */
    private function contentOutputs(array $seeded): array
    {
        $id = $seeded['template'];

        return ["templates/{$id}/blocks", "blocks/{$seeded['block']}", "templates/{$id}/preview", "templates/{$id}/pdf"];
    }

    /** @return array<string, array{string}> */
    public static function workingStatuses(): array
    {
        return ['borrador' => ['draft'], 'en revisión' => ['in_review'], 'rechazada' => ['rejected']];
    }

    #[DataProvider('workingStatuses')]
    public function test_a_reader_gets_only_what_is_published(string $status): void
    {
        $seeded = $this->seedRevision($this->seedUser(), $status);
        // Bloque que solo existe en la copia de trabajo.
        $newBlock = (string) Str::uuid();
        TemplateBlock::query()->forceCreate([
            'id' => $newBlock, 'template_id' => $seeded['template'], 'block_type' => 'content', 'title' => 'Nuevo '.self::DRAFT,
            'default_content' => $this->tiptap(self::DRAFT), 'block_state' => 'editable', 'sort_order' => 2,
        ]);
        $reader = $this->seedUser(self::READER);

        foreach ([...$this->contentOutputs($seeded), "templates/{$seeded['template']}/versions/{$seeded['version']}/pdf"] as $output) {
            $body = $this->bodyFor($reader, $output);
            $this->assertStringContainsString(self::PUBLISHED, $body, $output);
            $this->assertStringNotContainsString(self::DRAFT, $body, $output);
        }
        foreach (['templates', 'templates/'.$seeded['template']] as $output) {
            $body = $this->bodyFor($reader, $output);
            $this->assertStringContainsString('Plantilla publicada', $body, $output);
            $this->assertStringNotContainsString(self::DRAFT, $body, $output);
        }
        $this->actingAsUser($reader)->getJson('/api/v1/blocks/'.$newBlock)->assertNotFound();
    }

    #[DataProvider('workingStatuses')]
    public function test_the_creator_and_the_read_only_admin_get_the_working_copy(string $status): void
    {
        $creator = $this->seedUser(self::READER);
        $seeded = $this->seedRevision($creator, $status);

        foreach (['creador' => $creator, 'admin de lectura' => $this->seedUser(['dms.admin.read'])] as $name => $viewer) {
            foreach ([...$this->contentOutputs($seeded), 'templates', 'templates/'.$seeded['template']] as $output) {
                $this->assertStringContainsString(self::DRAFT, $this->bodyFor($viewer, $output), $name.' '.$output);
            }
        }
    }

    public function test_a_reviewer_gets_the_working_copy_only_while_it_is_in_review(): void
    {
        $reviewer = $this->seedUser(self::READER);
        foreach (['in_review' => self::DRAFT, 'draft' => self::PUBLISHED, 'rejected' => self::PUBLISHED] as $status => $expected) {
            $seeded = $this->seedRevision($this->seedUser(), $status);
            TemplateReviewer::query()->forceCreate([
                'id' => (string) Str::uuid(), 'template_id' => $seeded['template'], 'user_id' => $reviewer, 'stage' => 1, 'status' => 'pending',
            ]);

            foreach ($this->contentOutputs($seeded) as $output) {
                $this->assertStringContainsString($expected, $this->bodyFor($reviewer, $output), $status.' '.$output);
            }
        }
    }

    public function test_the_options_to_create_a_document_show_the_published_template(): void
    {
        $creator = $this->seedUser();
        $seeded = $this->seedRevision($creator, 'draft');
        $head = Template::query()->withoutGlobalScopes()->findOrFail($seeded['template'])->headVersion;
        $head->update(['snapshot_data' => array_replace_recursive($head->snapshot_data, ['template' => ['module_id' => 'MOD-1']])]);

        $body = $this->bodyFor($this->seedUser([...self::READER, 'document.create']), 'documents/creation-options?module_id=MOD-1');

        $this->assertStringContainsString('Plantilla publicada', $body);
        $this->assertStringContainsString($seeded['version'], $body);
        $this->assertStringNotContainsString(self::DRAFT, $body);
    }
}
