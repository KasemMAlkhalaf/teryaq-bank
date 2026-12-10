<?php

namespace Database\Seeders;

use App\Modules\Identity\Models\Permission;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Permissions;
use Illuminate\Database\Seeder;

/**
 * Syncs roles and permissions to {@see Permissions}. Safe to run any time,
 * in any environment (it's how permission changes are deployed).
 */
class RolesAndPermissionsSeeder extends Seeder
{
    public function run(): void
    {
        foreach (Permissions::all() as $name => $label) {
            Permission::updateOrCreate(['name' => $name], ['label_ar' => $label]);
        }
        Permission::whereNotIn('name', array_keys(Permissions::all()))->delete();

        $ids = Permission::pluck('id', 'name');
        foreach (Permissions::byRole() as $roleName => $permissions) {
            [$ar, $en] = Permissions::roleLabels()[$roleName];
            $role = Role::updateOrCreate(['name' => $roleName], ['label_ar' => $ar, 'label_en' => $en]);
            $role->permissions()->sync($ids->only($permissions)->values());
        }
    }
}
