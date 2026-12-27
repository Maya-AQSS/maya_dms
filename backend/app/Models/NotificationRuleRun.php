<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * Local run-state for scheduled rules (cron due-ness), avoiding cross-DB writes.
 */
#[Table('notification_rule_runs', key: 'rule_id', incrementing: false, timestamps: false)]
#[Fillable(['rule_id', 'last_run_at'])]
class NotificationRuleRun extends Model
{
    protected function casts(): array
    {
        return ['last_run_at' => 'datetime'];
    }
}
