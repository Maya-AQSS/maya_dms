<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Models\Comment;
use App\Models\CommentEdit;
use App\Models\DocumentBlock;
use App\Models\TemplateBlock;
use App\Repositories\Contracts\CommentRepositoryInterface;
use DateTimeInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class CommentRepository implements CommentRepositoryInterface
{
    /**
     * Localiza un comentario por su ID o lanza ModelNotFoundException.
     */
    public function findOrFail(string $id, ?string $readerUserId = null): Comment
    {
        $query = Comment::query()
            ->select('comments.*')
            ->with('author:id,name')
            ->withCount('edits');
        $this->applyReaderState($query, $readerUserId);

        return $query->findOrFail($id);
    }

    /**
     * Lista comentarios paginados por recurso comentable.
     */
    public function listForResource(
        string $commentableType,
        string $commentableId,
        int $commentableVersion,
        int $perPage,
        ?string $readerUserId = null,
    ): LengthAwarePaginator {
        $query = Comment::withTrashed()
            ->select('comments.*')
            ->where('commentable_type', $commentableType)
            ->where('commentable_id', $commentableId)
            ->where('commentable_version', $commentableVersion)
            ->with('author:id,name')
            ->withCount('edits')
            ->orderBy('created_at', 'desc');

        $this->applyReaderState($query, $readerUserId);

        return $query->paginate($perPage);
    }

    /**
     * @return Collection<int, Comment>
     */
    public function listForBlock(
        string $commentableType,
        string $commentableId,
        int $commentableVersion,
        string $blockableType,
        string $blockableId,
        ?string $readerUserId = null,
    ): Collection {
        $query = Comment::withTrashed()
            ->select('comments.*')
            ->where('commentable_type', $commentableType)
            ->where('commentable_id', $commentableId)
            ->where('commentable_version', $commentableVersion)
            ->where('blockable_type', $blockableType)
            ->where('blockable_id', $blockableId)
            ->with('author:id,name')
            ->withCount('edits')
            ->orderBy('created_at', 'asc');

        $this->applyReaderState($query, $readerUserId);

        return $query->get();
    }

    /**
     * Crea un comentario.
     */
    public function create(array $attributes): Comment
    {
        return Comment::create($attributes);
    }

    /**
     * Actualiza el cuerpo del comentario y guarda la versión anterior en comment_edits.
     */
    public function update(string $commentId, string $newBody, string $editedBy): Comment
    {
        $comment = $this->findOrFail($commentId);

        CommentEdit::create([
            'comment_id' => $comment->id,
            'previous_body' => $comment->body,
            'edited_by' => $editedBy,
            'edited_at' => now(),
        ]);

        $comment->update(['body' => $newBody]);

        return $comment->loadCount('edits');
    }

    /**
     * Busca un comentario por ID ignorando scopes globales.
     */
    public function findWithoutScopesById(string $id): ?Comment
    {
        return Comment::withoutGlobalScopes()->find($id);
    }

    /**
     * Marca un comentario como eliminado.
     */
    public function delete(string $commentId, string $deletedBy, string $deletedByName): void
    {
        $comment = $this->findOrFail($commentId);
        $comment->deleted_by = $deletedBy;
        $comment->deleted_by_name = $deletedByName;
        $comment->save();
        $comment->delete();
    }

    /**
     * Indica si existe un bloque de plantilla para una plantilla.
     */
    public function existsTemplateBlockForTemplate(string $blockId, string $templateId): bool
    {
        return TemplateBlock::query()
            ->where('id', $blockId)
            ->where('template_id', $templateId)
            ->exists();
    }

    /**
     * Indica si existe un bloque de documento para un documento.
     */
    public function existsDocumentBlockForDocument(string $blockId, string $documentId): bool
    {
        return DocumentBlock::query()
            ->where('id', $blockId)
            ->where('document_id', $documentId)
            ->exists();
    }

    /**
     * Indica si existen comentarios visibles para el usuario autenticado
     * sobre un recurso comentable dado (type + id).
     *
     * El scope global `user_access` del modelo Comment se aplica automáticamente,
     * replicando exactamente la semántica de `$model->comments()->exists()`.
     */
    public function existsForCommentable(string $commentableType, string $commentableId): bool
    {
        return Comment::query()
            ->where('commentable_type', $commentableType)
            ->where('commentable_id', $commentableId)
            ->exists();
    }

    /**
     * Indica si el autor tiene, desde esa fecha, algún comentario sin borrar en el recurso,
     * lo vea o no el usuario actual.
     */
    public function authorHasActiveCommentOnCommentable(
        string $commentableType,
        string $commentableId,
        string $authorId,
        DateTimeInterface $since,
    ): bool {
        return Comment::withoutGlobalScopes()
            ->where('commentable_id', $commentableId)
            ->where('commentable_type', $commentableType)
            ->where('author_id', $authorId)
            ->where('created_at', '>=', $since)
            ->whereNull('deleted_at')
            ->exists();
    }

    /**
     * Enriquece la consulta con `is_read_by_me` para el usuario lector.
     */
    private function applyReaderState(Builder $query, ?string $readerUserId): void
    {
        if ($readerUserId === null || $readerUserId === '') {
            $query->selectRaw('false AS is_read_by_me');

            return;
        }

        $query->leftJoin('comment_reads', function ($join) use ($readerUserId): void {
            $join->on('comment_reads.comment_id', '=', 'comments.id')
                ->where('comment_reads.user_id', '=', $readerUserId);
        })->selectRaw(
            'CASE WHEN comment_reads.comment_id IS NOT NULL OR comments.author_id = ? THEN true ELSE false END AS is_read_by_me',
            [$readerUserId],
        );
    }
}
