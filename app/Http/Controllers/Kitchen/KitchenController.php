<?php

namespace App\Http\Controllers\Kitchen;

use App\Http\Controllers\Controller;
use App\Models\StaffUser;
use App\Services\Kitchen\Health\KitchenOverview;
use Illuminate\Contracts\View\View;

/**
 * Base for the Kitchen Operations pages (Phase 1A). They read the application database only:
 * no page opens a Quinos connection.
 */
abstract class KitchenController extends Controller
{
    public const PERM_VIEW = 'kitchen.exceptions.view';
    public const PERM_WORK = 'kitchen.exceptions.work';
    public const PERM_DECIDE = 'kitchen.exceptions.decide';
    public const PERM_RULES = 'kitchen.exceptions.rules';
    public const PERM_INVESTIGATE = 'kitchen.investigation.view';
    public const PERM_RAW = 'kitchen.investigation.raw';
    public const PERM_REPORT = 'kitchen.incidents.create';
    public const PERM_HEALTH = 'kitchen.health.view';
    public const PERM_STATIONS = 'kitchen.stations.view';
    public const PERM_STATIONS_MANAGE = 'kitchen.stations.manage';

    protected function staff(): StaffUser
    {
        return app('currentStaffUser');
    }

    protected function need(string ...$permissions): StaffUser
    {
        $staff = $this->staff();
        foreach ($permissions as $p) {
            if ($staff->hasAccess($p)) {
                return $staff;
            }
        }
        abort(403);
    }

    /** The kitchen tables are not in this database yet (development: migrate by hand). */
    protected function notReady(string $title): ?View
    {
        return KitchenOverview::tablesReady() ? null : view('kitchen.not-migrated', ['title' => $title]);
    }
}
