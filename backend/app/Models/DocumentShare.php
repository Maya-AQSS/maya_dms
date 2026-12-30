<?php

declare(strict_types=1);

namespace App\Models;

use App\Observers\DocumentShareObserver;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[ObservedBy(DocumentShareObserver::class)]
#[Table(keyType: 'string', incrementing: false)]
#[Fillable([
    'document_id',
    'user_id',
    'permission',
    'granted_by',
])]
class DocumentShare extends Model
{
    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }
}
