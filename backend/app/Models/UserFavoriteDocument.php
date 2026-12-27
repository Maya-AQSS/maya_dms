<?php

declare(strict_types=1);

namespace App\Models;

use App\Observers\UserFavoriteDocumentObserver;
use App\Repositories\Eloquent\UserFavoriteRepository;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * PK compuesta (user_id, document_id). No usar save() vía Eloquent;
 * la persistencia va por {@see UserFavoriteRepository}.
 */
#[ObservedBy(UserFavoriteDocumentObserver::class)]
#[Table('user_favorite_documents', incrementing: false)]
#[Fillable([
    'user_id',
    'document_id',
])]
class UserFavoriteDocument extends Model
{
    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }
}
