<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\DocumentBlock;
use App\Models\TemplateBlock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\SeedsReviewWorkflow;
use Tests\TestCase;

/**
 * Dos peticiones a la vez no pueden pisarse. Con todo dentro de la transacción de la prueba no
 * se puede lanzar una carrera, pero sí ver el orden que la evita: primero se bloquea la fila,
 * después se vuelve a leer el estado y solo entonces se escribe.
 */
final class EntityLockingTest extends TestCase
{
    use RefreshDatabase;
    use SeedsReviewWorkflow;

    /** @return array<string, array{string, string, string, array<string, mixed>}> */
    public static function documentWrites(): array
    {
        return [
            'editar datos' => ['draft', 'PATCH', '', ['title' => 'Otro']],
            'editar un bloque' => ['draft', 'PUT', '/blocks/{block}', ['content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Otro']]]]]],
            'enviar' => ['draft', 'POST', '/submit', ['changelog' => 'Envío']],
            'compartir' => ['draft', 'POST', '/shares', ['user_id' => '{user}', 'permission' => 'read']],
            'ceder' => ['draft', 'POST', '/delegate', ['new_owner_id' => '{user}']],
            'borrar' => ['draft', 'DELETE', '', []],
            'publicar' => ['unreviewed', 'POST', '/publish', ['changelog' => 'Publicación']],
            'versión nueva' => ['published', 'POST', '/new-version', []],
            'aprobar' => ['in_review', 'POST', '/reviews/{review}/approve', []],
            'rechazar' => ['in_review', 'POST', '/reviews/{review}/reject', ['rejection_reason' => 'Faltan datos']],
        ];
    }

    /** @param array<string, mixed> $body */
    #[DataProvider('documentWrites')]
    public function test_a_document_is_locked_and_read_again_before_writing(string $state, string $method, string $path, array $body): void
    {
        [$owner, $reviewer] = [$this->member(), $this->member()];
        $template = in_array($state, ['draft', 'in_review'], true)
            ? $this->publishedTemplate($owner, documentReviewers: [$reviewer])
            : $this->publishedTemplate($owner, ['visibility_level' => 'personal']);
        $document = $this->draftDocument($template, $owner);
        if (! in_array($state, ['draft', 'unreviewed'], true)) {
            $this->submitDocument($document, $owner);
        }
        $replace = fn (string $text): string => strtr($text, [
            '{block}' => (string) DocumentBlock::query()->where('document_id', $document)->value('id'),
            '{review}' => (string) DB::table('document_reviews')->where('document_id', $document)->value('id'),
            '{user}' => $reviewer,
        ]);

        $this->assertLocksBeforeWriting('documents', fn () => $this->actingAsUser($state === 'in_review' ? $reviewer : $owner)
            ->json($method, "/api/v1/documents/{$document}".$replace($path), array_map(fn (mixed $v): mixed => is_string($v) ? $replace($v) : $v, $body))
            ->assertSuccessful());
    }

    /** @return array<string, array{string, string, string, array<string, mixed>}> */
    public static function templateWrites(): array
    {
        return [
            'editar datos' => ['draft', 'PATCH', 'templates/{template}', ['name' => 'Otra']],
            'crear un bloque' => ['draft', 'POST', 'templates/{template}/blocks', ['title' => 'Nuevo']],
            'editar un bloque' => ['draft', 'PUT', 'blocks/{block}', ['title' => 'Otro']],
            'editar varios bloques' => ['draft', 'PUT', 'blocks/bulk', ['ids' => ['{block}'], 'block_state' => 'optional']],
            'ordenar los bloques' => ['draft', 'PATCH', 'templates/{template}/blocks/reorder', ['block_ids' => ['{block}']]],
            'borrar un bloque' => ['draft', 'DELETE', 'blocks/{block}', []],
            'asignar validadores' => ['draft', 'POST', 'templates/{template}/reviewers', ['user_ids' => ['{user}']]],
            'asignar validadores de documento' => ['draft', 'POST', 'templates/{template}/document-reviewers', ['user_ids' => ['{user}']]],
            'enviar' => ['draft', 'POST', 'templates/{template}/submit-review', ['changelog' => 'Envío']],
            'borrar' => ['draft', 'DELETE', 'templates/{template}', []],
            'aprobar' => ['in_review', 'POST', 'templates/{template}/approve-review', []],
            'rechazar' => ['in_review', 'POST', 'templates/{template}/reject-review', []],
            'versión nueva' => ['published', 'POST', 'templates/{template}/new-version', []],
        ];
    }

    /** @param array<string, mixed> $body */
    #[DataProvider('templateWrites')]
    public function test_a_template_is_locked_and_read_again_before_writing(string $state, string $method, string $path, array $body): void
    {
        [$owner, $reviewer] = [$this->member(), $this->member()];
        $template = $state === 'published' ? $this->publishedTemplate($owner) : $this->draftTemplate($owner, [], [$reviewer], [$reviewer]);
        if ($state === 'in_review') {
            $this->actingAsUser($owner)->postJson("/api/v1/templates/{$template}/submit-review", ['changelog' => 'Envío'])->assertOk();
        }
        $ids = ['{template}' => $template, '{block}' => (string) TemplateBlock::query()->where('template_id', $template)->value('id'), '{user}' => $reviewer];
        $replace = fn (mixed $value): mixed => is_array($value) ? array_map(fn (string $v): string => strtr($v, $ids), $value) : strtr($value, $ids);

        $this->assertLocksBeforeWriting('templates', fn () => $this->actingAsUser($state === 'in_review' ? $reviewer : $owner)
            ->json($method, '/api/v1/'.$replace($path), array_map($replace, $body))
            ->assertSuccessful());
    }

    private function assertLocksBeforeWriting(string $table, callable $request): void
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $request();
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        $first = fn (string $pattern, int $from = 0): int => (int) (array_find_key(
            $queries,
            fn (string $sql, int $at): bool => $at >= $from && preg_match($pattern, $sql) === 1,
        ) ?? PHP_INT_MAX);
        $lock = $first("/from \"{$table}\" .*for update$/");
        $write = $first('/^(insert|update|delete)/');

        $this->assertLessThan($write, $lock, 'Escribe sin haber bloqueado la fila.');
        $this->assertLessThan($write, $first("/from \"{$table}\"(?!.*for update$)/", $lock), 'Escribe con el estado leído antes de bloquear.');
    }
}
