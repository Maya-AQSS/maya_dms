<?php

declare(strict_types=1);

namespace App\Models;

use App\Observers\ProcessObserver;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

#[ObservedBy(ProcessObserver::class)]
#[Table('processes', keyType: 'string', incrementing: false)]
#[Fillable([
    'code',
    'name',
    'alias',
    'icon',
    'color',
    'description',
    'process_parent_id',
])]
class Process extends Model
{
    use SoftDeletes;

    public function templates(): HasMany
    {
        return $this->hasMany(Template::class);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(Document::class);
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'process_parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'process_parent_id')->orderBy('code');
    }
}
