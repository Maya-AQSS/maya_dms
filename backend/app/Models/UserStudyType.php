<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Asignación de un tipo de estudio a un usuario.
 *
 * Tabla de solo lectura: en `local` y producción es la vista `user_study_types` (FDW sobre
 * origen remoto o `user_study_types_source` en desarrollo). En `testing` es tabla física homónima.
 * No admite escritura vía Eloquent.
 */
#[Table('user_study_types', keyType: 'string', incrementing: false)]
class UserStudyType extends Model
{
    public function studyType(): BelongsTo
    {
        return $this->belongsTo(StudyType::class, 'study_type_id', 'id');
    }
}
