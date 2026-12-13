<?php

namespace Database\Seeders;

use App\Modules\System\Model\Permission;
use App\Modules\System\Model\Role;
use Illuminate\Database\Seeder;

class EquipmentControlPermissionSeeder extends Seeder
{
    public function run(): void
    {
        $permission = Permission::query()->firstOrCreate(
            ['code' => 'equipment.simulator.control'],
            ['name' => '控制设备模拟器', 'type' => 'api'],
        );
        $role = Role::query()->where('code', 'equipment_manager')->first();
        $role?->permissions()->syncWithoutDetaching([$permission->id]);
    }
}
