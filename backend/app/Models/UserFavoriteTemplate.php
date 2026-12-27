<?php

declare(strict_types=1);

namespace App\Models;

use App\Observers\UserFavoriteTemplateObserver;
use App\Repositories\Eloquent\UserFavoriteRepository;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * PK compuesta (user_id, template_version_id). No usar save() vía Eloquent;
 * la persistencia va por {@see UserFavoriteRepository}.
 */
#[ObservedBy(UserFavoriteTemplateObserver::class)]
#[Table('user_favorite_templates', incrementing: false)]
#[Fillable([
    'user_id',
    'template_version_id',
])]
class UserFavoriteTemplate extends Model
{
    public function templateVersion(): BelongsTo
    {
        return $this->belongsTo(EntityVersion::class, 'template_version_id');
    }
}
