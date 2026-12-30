<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Read-only projection of the dashboard's active scheduled rules, exposed
 * locally via the `notification_rules` FDW view. Never written from here.
 */
#[Table('notification_rules', timestamps: false)]
#[Unguarded]
class NotificationRule extends Model
{
    protected function casts(): array
    {
        return [
            'params' => 'array',
            'conditions' => 'array',
            'audience' => 'array',
        ];
    }

    #[Scope]
    protected function forApp(Builder $query, string $app): Builder
    {
        return $query->where('source_app', $app);
    }
}
