<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StaffAuditLog extends Model
{
    protected $fillable = [
        'actor_staff_user_id',
        'target_staff_user_id',
        'action',
        'description',
    ];

    /** Phase 6E.3A: the staff member who made the change (null once that account was deleted, or for the console). */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(StaffUser::class, 'actor_staff_user_id');
    }

    /** Phase 6E.3A: the staff account the change was about, for staff and permission changes. */
    public function target(): BelongsTo
    {
        return $this->belongsTo(StaffUser::class, 'target_staff_user_id');
    }
}
