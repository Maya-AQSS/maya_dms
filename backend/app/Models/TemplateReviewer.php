<?php

declare(strict_types=1);

namespace App\Models;

use App\Observers\TemplateReviewerObserver;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

#[ObservedBy(TemplateReviewerObserver::class)]
#[Table(keyType: 'string', incrementing: false)]
#[Fillable([
    'template_id',
    'user_id',
    'stage',
    'status',
])]
class TemplateReviewer extends Model
{
    use HasUuids, SoftDeletes;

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
        return $this->belongsTo(User::class);
    }
}
