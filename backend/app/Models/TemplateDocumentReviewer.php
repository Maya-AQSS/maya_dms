<?php

declare(strict_types=1);

namespace App\Models;

use App\Events\TemplateReviewersChanged;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Pool de posibles revisores de documento para una plantilla.
 *
 * PK compuesta (template_id, user_id) — no hay identidad propia por fila.
 * Esta tabla define quiénes pueden ser elegidos como revisores al crear un
 * documento desde la plantilla. El `stage` fija el orden en validación secuencial.
 *
 * NOTA: NO se ata observer aquí — Eloquent no soporta nativamente PK
 * compuestas y los events.created/updated rompen el flow. Los cambios los
 * audita {@see TemplateReviewersChanged}, con la lista entera.
 */
#[Table(keyType: 'string', incrementing: false)]
#[Fillable([
    'template_id',
    'user_id',
    'stage',
])]
class TemplateDocumentReviewer extends Model
{
    protected $primaryKey = ['template_id', 'user_id'];

    protected function casts(): array
    {
        return [
            'stage' => 'integer',
        ];
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(Template::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
