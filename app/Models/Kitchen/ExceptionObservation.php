<?php

namespace App\Models\Kitchen;

/** Append-only: a repeated detection of the same fingerprint. */
class ExceptionObservation extends KitchenModel
{
    public $timestamps = false;

    protected $table = 'kitchen_exception_observations';

    protected $casts = ['details' => 'array', 'observed_at' => 'datetime'];
}
