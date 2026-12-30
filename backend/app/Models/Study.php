<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Table(keyType: 'string', incrementing: false, timestamps: false)]
#[Fillable(['id', 'study_type_id', 'name'])]
class Study extends Model
{
    public function studyType(): BelongsTo
    {
        return $this->belongsTo(StudyType::class);
    }

    public function courseModules(): HasMany
    {
        return $this->hasMany(CourseModule::class);
    }
}
