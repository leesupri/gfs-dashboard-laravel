<?php

namespace App\Models\Kitchen;

use Illuminate\Database\Eloquent\Model;

/**
 * Base for the kitchen_* tables in the application database (never Quinos).
 * The connection follows config kitchen.app_connection, so a dry run can point
 * every model at a throw-away in-memory database.
 */
abstract class KitchenModel extends Model
{
    protected $guarded = ['id'];

    public function getConnectionName(): ?string
    {
        return (string) config('kitchen.app_connection', 'mysql');
    }
}
