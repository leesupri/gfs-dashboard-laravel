<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A recipient group a sender may choose; addresses are entered by an administrator. */
class MenuCostRecipientGroup extends Model
{
    protected $connection = 'mysql';

    protected $fillable = ['key', 'name', 'emails', 'active', 'receives_daily', 'receives_weekly', 'custom'];

    protected $casts = [
        'emails'          => 'array',
        'active'          => 'boolean',
        'receives_daily'  => 'boolean',
        'receives_weekly' => 'boolean',
        'custom'          => 'boolean',
    ];

    /** Valid, unique addresses of this group. */
    public function addresses(): array
    {
        return array_values(array_unique(array_filter(
            array_map(fn ($e) => strtolower(trim((string) $e)), (array) $this->emails),
            fn ($e) => filter_var($e, FILTER_VALIDATE_EMAIL) !== false,
        )));
    }

    /** Groups a sender may choose right now: active and with at least one address. */
    public static function sendable()
    {
        return static::where('active', true)->orderBy('custom')->orderBy('name')->get()
            ->filter(fn (self $g) => $g->addresses() !== [])->values();
    }
}
