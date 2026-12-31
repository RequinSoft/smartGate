<?php

namespace Database\Seeders;

use App\Support\Permissions;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class RoleSeeder extends Seeder
{
    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $permissions = Permissions::names();
        foreach ($permissions as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
        foreach ([
            'Administrador' => $permissions,
            'Operador' => [...Permissions::LEGACY['people.manage'], ...Permissions::LEGACY['vehicles.manage'], ...Permissions::LEGACY['rfid.manage'], 'movements.view', 'areas.view'],
            'Auditor' => ['movements.view', 'reports.export', 'audit.view', 'areas.view'],
        ] as $name => $grants) {
            Role::findOrCreate($name, 'web')->syncPermissions($grants);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
