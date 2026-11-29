<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model as Eloquent;
use Spatie\Activitylog\Contracts\Activity as ActivityContract;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class Setting extends Eloquent
{
    use LogsActivity;

    protected $fillable = ['key', 'value'];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logFillable()
            ->dontSubmitEmptyLogs()
            ->logOnlyDirty();
    }

    /**
     * Central API clients cannot be causers in tenant activity logs because
     * the tenant activity_log.causer_id foreign key references tenant users.
     */
    public function tapActivity(ActivityContract $activity, string $eventName): void
    {
        if ($activity->causer_type === ApiClient::class) {
            $activity->causer()->dissociate();
        }
    }
}
