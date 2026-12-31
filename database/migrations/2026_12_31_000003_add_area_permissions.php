<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    private const PERMISSIONS = ['areas.view', 'areas.create', 'areas.edit', 'areas.assign'];

    public function up(): void
    {
        DB::transaction(function (): void {
            foreach (self::PERMISSIONS as $name) {
                DB::table('permissions')->insertOrIgnore(['name' => $name, 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
            }
            $ids = DB::table('permissions')->where('guard_name', 'web')->pluck('id', 'name');
            foreach ([
                'movements.view' => ['areas.view'],
                'reports.export' => ['areas.view'],
                'devices.edit' => self::PERMISSIONS,
            ] as $previous => $permissions) {
                if (! isset($ids[$previous])) {
                    continue;
                }
                $roles = DB::table('role_has_permissions')->where('permission_id', $ids[$previous])->pluck('role_id');
                $models = DB::table('model_has_permissions')->where('permission_id', $ids[$previous])->get(['model_type', 'model_id']);
                foreach ($permissions as $name) {
                    foreach ($roles as $roleId) {
                        DB::table('role_has_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $ids[$name]]);
                    }
                    foreach ($models as $model) {
                        DB::table('model_has_permissions')->insertOrIgnore([
                            'model_type' => $model->model_type, 'model_id' => $model->model_id, 'permission_id' => $ids[$name],
                        ]);
                    }
                }
            }
            foreach (DB::table('roles')->where('name', 'Administrador')->where('guard_name', 'web')->pluck('id') as $roleId) {
                foreach (self::PERMISSIONS as $name) {
                    DB::table('role_has_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $ids[$name]]);
                }
            }
        });
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        throw new RuntimeException('No se pueden revertir los permisos de áreas sin perder asignaciones posteriores. Restaure un respaldo.');
    }
};
