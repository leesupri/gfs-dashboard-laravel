<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One recipient of one alert on one channel. "accepted" means the mail server accepted the
 * message; it is not proof that it reached the inbox.
 */
class MenuCostAlertDelivery extends Model
{
    protected $connection = 'mysql';

    public const STATUSES = [
        'queued'   => 'Queued',
        'sending'  => 'Sending',
        'accepted' => 'Accepted by mail server',
        'failed'   => 'Failed',
    ];

    protected $fillable = [
        'alert_id', 'channel', 'recipient', 'group_name', 'status', 'attempts', 'last_error',
        'last_attempt_at', 'accepted_at', 'next_attempt_at',
    ];

    protected $casts = [
        'attempts'        => 'integer',
        'last_attempt_at' => 'datetime',
        'accepted_at'     => 'datetime',
        'next_attempt_at' => 'datetime',
    ];

    public function alert(): BelongsTo
    {
        return $this->belongsTo(MenuCostAlert::class, 'alert_id');
    }
}
