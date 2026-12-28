<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    private const LEGACY = [
        'people.manage' => ['people.view', 'people.create', 'people.edit', 'people.deactivate', 'people.reactivate'],
        'vehicles.manage' => ['vehicles.view', 'vehicles.create', 'vehicles.edit', 'vehicles.deactivate', 'vehicles.reactivate', 'vehicles.delete'],
        'rfid.manage' => ['rfid.view', 'rfid.create', 'rfid.assign', 'rfid.revoke', 'rfid.retry'],
        'devices.manage' => ['devices.view', 'devices.create', 'devices.edit', 'devices.deactivate', 'devices.reactivate', 'devices.delete', 'devices.poll'],
        'integrations.manage' => ['groups.view', 'integrations.view', 'integrations.configure', 'integrations.sync', 'interfaceh.view', 'interfaceh.generate', 'interfaceh.revoke'],
        'settings.manage' => ['settings.integration', 'companies.view', 'companies.create', 'companies.edit', 'companies.delete', 'smtp.view', 'smtp.edit', 'smtp.test', 'timezone.view', 'timezone.edit'],
        'users.manage' => ['users.view', 'users.create', 'users.edit', 'roles.view', 'roles.edit'],
        'backups.manage' => ['backups.view', 'backups.create', 'backups.upload', 'backups.download', 'backups.restore'],
    ];

    public function up(): void
    {
        DB::transaction(function (): void {
            $names = array_unique(['movements.view', 'reports.export', 'audit.view', ...array_merge(...array_values(self::LEGACY))]);
            foreach ($names as $name) {
                DB::table('permissions')->insertOrIgnore(['name' => $name, 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
            }
            $ids = DB::table('permissions')->where('guard_name', 'web')->pluck('id', 'name');
            foreach (self::LEGACY as $old => $newPermissions) {
                if (! isset($ids[$old])) {
                    continue;
                }
                $roles = DB::table('role_has_permissions')->where('permission_id', $ids[$old])->get(['role_id']);
                $models = DB::table('model_has_permissions')->where('permission_id', $ids[$old])->get(['model_type', 'model_id']);
                foreach ($newPermissions as $name) {
                    foreach ($roles as $row) {
                        DB::table('role_has_permissions')->insertOrIgnore(['role_id' => $row->role_id, 'permission_id' => $ids[$name]]);
                    }
                    foreach ($models as $row) {
                        DB::table('model_has_permissions')->insertOrIgnore(['model_type' => $row->model_type, 'model_id' => $row->model_id, 'permission_id' => $ids[$name]]);
                    }
                }
                DB::table('role_has_permissions')->where('permission_id', $ids[$old])->delete();
                DB::table('model_has_permissions')->where('permission_id', $ids[$old])->delete();
                DB::table('permissions')->where('id', $ids[$old])->delete();
            }
        });
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        throw new RuntimeException('No se pueden revertir los permisos sin perder asignaciones posteriores. Restaure un respaldo.');
    }
};
