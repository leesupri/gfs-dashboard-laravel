<?php

namespace App\Models\Kitchen;

/** A monitoring or routing setting that overrides its config default (system or one station). */
class KitchenSetting extends KitchenModel
{
    protected $table = 'kitchen_settings';

    protected $casts = ['version' => 'integer'];
}
