<?php

declare(strict_types=1);

namespace App\Models;

use App\Observers\DocumentVersionBlockLayerObserver;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * Tabla pivote versión de documento↔bloque con payload incremental (PK compuesta, sin columna `id`).
 */
#[ObservedBy(DocumentVersionBlockLayerObserver::class)]
#[Table('document_version_block_layers', incrementing: false)]
#[Fillable([
    'document_version_id',
    'document_block_id',
    'sort_order',
    'inherits_from_previous_publication',
    'removed',
    'override_payload',
])]
class DocumentVersionBlockLayer extends Pivot
{
    protected $foreignKey = 'document_version_id';

    protected $relatedKey = 'document_block_id';

    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
            'inherits_from_previous_publication' => 'boolean',
            'removed' => 'boolean',
            'override_payload' => 'array',
        ];
    }

    public function documentVersion(): BelongsTo
    {
        return $this->belongsTo(DocumentVersion::class);
    }
}
