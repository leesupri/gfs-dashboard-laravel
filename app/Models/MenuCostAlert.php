<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One Menu Engineering cost alert. Notification status (delivery_status) and investigation
 * status (workflow_status) are separate: an alert can be "sent" and still "open".
 */
class MenuCostAlert extends Model
{
    protected $connection = 'mysql';

    public const TYPES = [
        'single'    => 'Single item',
        'batch'     => 'Batch',
        'digest'    => 'Scheduled digest',
        'detection' => 'Cost change detection',
    ];

    public const SEVERITIES = [
        'critical'   => 'Critical',
        'high'       => 'High cost',
        'warning'    => 'Warning',
        'data_issue' => 'Data issue',
        'ok'         => 'Below thresholds',
    ];

    /** Highest first; used to pick an alert's overall severity. */
    public const SEVERITY_RANK = ['ok' => 0, 'data_issue' => 1, 'warning' => 2, 'high' => 3, 'critical' => 4];

    public const DELIVERY = [
        'draft'   => 'Draft',
        'queued'  => 'Queued',
        'sent'    => 'Sent',
        'partial' => 'Partly sent',
        'failed'  => 'Failed',
    ];

    public const WORKFLOW = [
        'open'         => 'Open',
        'acknowledged' => 'Acknowledged',
        'under_review' => 'Under review',
        'resolved'     => 'Resolved',
        'dismissed'    => 'Dismissed',
    ];

    public const UNRESOLVED = ['open', 'acknowledged', 'under_review'];

    protected $fillable = [
        'reference', 'type', 'source', 'severity', 'sender_staff_id', 'sender_name', 'subject',
        'period_from', 'period_to', 'calculated_at', 'price_level', 'cost_basis', 'scope', 'item_count',
        'summary', 'recipients', 'notes', 'delivery_status', 'workflow_status', 'assigned_staff_id',
        'acknowledged_by', 'acknowledged_at', 'resolved_by', 'resolved_at', 'resolution_notes',
        'send_count', 'last_sent_at', 'last_reminded_at',
    ];

    protected $casts = [
        'period_from'      => 'date',
        'period_to'        => 'date',
        'calculated_at'    => 'datetime',
        'acknowledged_at'  => 'datetime',
        'resolved_at'      => 'datetime',
        'last_sent_at'     => 'datetime',
        'last_reminded_at' => 'datetime',
        'summary'          => 'array',
        'recipients'       => 'array',
        'price_level'      => 'integer',
        'item_count'       => 'integer',
        'send_count'       => 'integer',
    ];

    public function items(): HasMany
    {
        return $this->hasMany(MenuCostAlertItem::class, 'alert_id');
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(MenuCostAlertDelivery::class, 'alert_id');
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(StaffUser::class, 'sender_staff_id');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(StaffUser::class, 'assigned_staff_id');
    }

    public function acknowledger(): BelongsTo
    {
        return $this->belongsTo(StaffUser::class, 'acknowledged_by');
    }

    public function resolver(): BelongsTo
    {
        return $this->belongsTo(StaffUser::class, 'resolved_by');
    }

    public function isUnresolved(): bool
    {
        return in_array($this->workflow_status, self::UNRESOLVED, true);
    }

    public static function highest(iterable $severities): string
    {
        $best = 'ok';
        foreach ($severities as $s) {
            if ((self::SEVERITY_RANK[$s] ?? 0) > self::SEVERITY_RANK[$best]) {
                $best = $s;
            }
        }

        return $best;
    }
}
