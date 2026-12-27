<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

// We disable timestamps since FDW tables might not have them
#[Table(keyType: 'string', incrementing: false, timestamps: false)]
#[Fillable(['id', 'name'])]
class StudyType extends Model
{
    public function studies(): HasMany
    {
        return $this->hasMany(Study::class);
    }
}
