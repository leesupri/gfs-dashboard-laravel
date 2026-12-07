<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The single "Void Report" became five void reports. Everyone who could open
 * the old Void Report (reports.void, now "Void Item") gets the four new ones,
 * so nobody loses access. Existing rows are left untouched.
 */
return new class extends Migration
{
    private const NEW_ROUTES = [
        'reports.voidCheck',
        'reports.voidCheckDetail',
        'reports.voidPayment',
        'reports.preOrderVoid',
    ];

    public function up(): void
    {
        $staffIds = DB::table('security_permissions')
            ->where('route_name', 'reports.void')
            ->where('can_view', true)
            ->pluck('staff_user_id');

        $now = now();
        foreach ($staffIds as $staffId) {
            foreach (self::NEW_ROUTES as $route) {
                DB::table('security_permissions')->insertOrIgnore([
                    'staff_user_id' => $staffId,
                    'route_name'    => $route,
                    'can_view'      => true,
                    'created_at'    => $now,
                    'updated_at'    => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        DB::table('security_permissions')->whereIn('route_name', self::NEW_ROUTES)->delete();
    }
};
