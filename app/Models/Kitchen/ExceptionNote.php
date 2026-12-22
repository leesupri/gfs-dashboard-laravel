<?php

namespace App\Models\Kitchen;

use App\Models\StaffUser;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Append-only investigation note. A correction is a new note that refers to the old one. */
class ExceptionNote extends KitchenModel
{
    public const UPDATED_AT = null;

    protected $table = 'kitchen_exception_notes';

    protected $casts = ['created_at' => 'datetime'];

    public function author(): BelongsTo
    {
        return $this->belongsTo(StaffUser::class, 'author_id');
    }
}
