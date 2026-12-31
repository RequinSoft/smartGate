<?php

namespace App\Support;

class Permissions
{
    public const LEGACY = [
        'people.manage' => ['people.view', 'people.create', 'people.edit', 'people.deactivate', 'people.reactivate'],
        'vehicles.manage' => ['vehicles.view', 'vehicles.create', 'vehicles.edit', 'vehicles.deactivate', 'vehicles.reactivate', 'vehicles.delete'],
        'rfid.manage' => ['rfid.view', 'rfid.create', 'rfid.assign', 'rfid.revoke', 'rfid.retry'],
        'devices.manage' => ['devices.view', 'devices.create', 'devices.edit', 'devices.deactivate', 'devices.reactivate', 'devices.delete', 'devices.poll'],
        'integrations.manage' => ['groups.view', 'integrations.view', 'integrations.configure', 'integrations.sync', 'interfaceh.view', 'interfaceh.generate', 'interfaceh.revoke'],
        'settings.manage' => ['settings.integration', 'companies.view', 'companies.create', 'companies.edit', 'companies.delete', 'smtp.view', 'smtp.edit', 'smtp.test', 'timezone.view', 'timezone.edit'],
        'users.manage' => ['users.view', 'users.create', 'users.edit', 'roles.view', 'roles.edit'],
        'backups.manage' => ['backups.view', 'backups.create', 'backups.upload', 'backups.download', 'backups.restore'],
    ];

    public const EXISTING = ['movements.view', 'reports.export', 'audit.view'];

    public const CAMERAS = ['cameras.view', 'cameras.create', 'cameras.edit', 'cameras.deactivate', 'cameras.reactivate', 'cameras.delete'];

    public const AREAS = ['areas.view', 'areas.create', 'areas.edit', 'areas.assign'];

    public static function names(): array
    {
        return array_values(array_unique([...self::EXISTING, ...array_merge(...array_values(self::LEGACY)), ...self::CAMERAS, ...self::AREAS]));
    }

    public static function actionsForView(string $ability): array
    {
        if (! str_ends_with($ability, '.view') || ! in_array($ability, self::names(), true)) {
            return [];
        }
        $prefix = substr($ability, 0, -4);

        $actions = array_values(array_filter(self::names(), fn (string $name) => $name !== $ability && str_starts_with($name, $prefix)));

        return $ability === 'movements.view' ? [...$actions, 'reports.export'] : $actions;
    }

    public static function moduleLabel(string $module): string
    {
        return [
            'people' => 'Personal', 'vehicles' => 'Vehículos', 'rfid' => 'RFID y asignaciones',
            'devices' => 'Dispositivos', 'areas' => 'Áreas', 'cameras' => 'Cámaras', 'groups' => 'Grupos', 'companies' => 'Empresas',
            'integrations' => 'HikCentral', 'settings' => 'Autorizaciones de configuración',
            'interfaceh' => 'API interfazH', 'users' => 'Usuarios', 'roles' => 'Roles',
            'backups' => 'Respaldos', 'smtp' => 'Correo SMTP', 'timezone' => 'Zona horaria',
            'movements' => 'Movimientos', 'reports' => 'Reportes', 'audit' => 'Auditoría',
        ][$module] ?? $module;
    }

    public static function label(string $permission): string
    {
        if ($permission === 'areas.assign') {
            return 'Asignar lectores';
        }
        if ($permission === 'settings.integration') {
            return 'Autorizar configuración de HikCentral';
        }
        $action = explode('.', $permission, 2)[1] ?? $permission;

        return [
            'view' => 'Consultar', 'create' => 'Crear', 'edit' => 'Editar', 'delete' => 'Eliminar',
            'deactivate' => 'Desactivar', 'reactivate' => 'Reactivar', 'assign' => 'Asignar',
            'revoke' => 'Revocar', 'retry' => 'Reintentar envíos', 'poll' => 'Leer eventos',
            'configure' => 'Configurar HikCentral', 'sync' => 'Sincronizar', 'generate' => 'Generar o rotar token',
            'upload' => 'Subir', 'download' => 'Descargar', 'restore' => 'Restaurar', 'test' => 'Enviar prueba',
            'export' => 'Exportar',
        ][$action] ?? $action;
    }
}
