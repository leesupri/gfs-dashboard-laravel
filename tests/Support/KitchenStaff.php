<?php

namespace Tests\Support;

use App\Models\SecurityPermission;
use App\Models\StaffUser;

/** Staff users with explicit Kitchen Operations permissions, for HTTP tests. */
trait KitchenStaff
{
    public const KITCHEN_ALL = ['kitchen.exceptions.view', 'kitchen.exceptions.work', 'kitchen.exceptions.decide', 'kitchen.exceptions.rules',
        'kitchen.investigation.view', 'kitchen.investigation.raw', 'kitchen.incidents.create', 'kitchen.health.view',
        'kitchen.stations.view', 'kitchen.stations.manage'];

    protected function kitchenStaff(array $permissions, string $name = 'Staff', bool $active = true): StaffUser
    {
        $user = StaffUser::create(['name' => $name, 'username' => 'k' . uniqid(), 'password' => bcrypt('x'), 'is_active' => $active]);
        foreach ($permissions as $route) {
            SecurityPermission::create(['staff_user_id' => $user->id, 'route_name' => $route, 'can_view' => true]);
        }

        return $user->load('permissions');
    }

    protected function actingAsStaff(StaffUser $user): static
    {
        return $this->withSession(['staff_user_id' => $user->id]);
    }
}
