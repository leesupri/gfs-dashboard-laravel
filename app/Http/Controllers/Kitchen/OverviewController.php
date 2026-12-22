<?php

namespace App\Http\Controllers\Kitchen;

use App\Services\Kitchen\Health\KitchenOverview;

class OverviewController extends KitchenController
{
    public function index(KitchenOverview $overview)
    {
        $this->need(self::PERM_VIEW);

        return $this->notReady('Operations Overview') ?? view('kitchen.overview', ['s' => $overview->summary()]);
    }
}
