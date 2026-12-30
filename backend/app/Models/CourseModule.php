<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Table(keyType: 'string', incrementing: false, timestamps: false)]
#[Fillable(['id', 'study_id', 'name'])]
class CourseModule extends Model
{
    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }
}
