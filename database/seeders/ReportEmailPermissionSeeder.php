<?php

namespace Database\Seeders;

use App\Models\SecurityPermission;
use App\Models\StaffUser;
use Illuminate\Database\Seeder;

/**
 * Grants the email-report permissions to the admin account (id = 1).
 *
 * Run with:
 *   php artisan db:seed --class=ReportEmailPermissionSeeder
 */
class ReportEmailPermissionSeeder extends Seeder
{
    public function run(): void
    {
        $admin = StaffUser::find(1);

        if (!$admin) {
            $this->command->warn('No staff user with id=1 found. Skipping.');
            return;
        }

        foreach (['reports.email', 'settings.reportSchedule'] as $route) {
            SecurityPermission::updateOrCreate(
                ['staff_user_id' => $admin->id, 'route_name' => $route],
                ['can_view' => true]
            );
        }

        $this->command->info('Email report permissions seeded for admin (id=1).');
    }
}
