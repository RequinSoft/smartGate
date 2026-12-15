<?php

namespace App\Support;

use App\Models\Company;
use App\Models\Device;
use App\Models\DeviceReader;
use App\Models\Group;
use App\Models\Person;
use App\Models\RfidAssignment;
use App\Models\RfidTag;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Database\Eloquent\Builder;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;

class AuditLog
{
    private const CATALOGS = [
        'audit-people' => Person::class,
        'audit-vehicles' => Vehicle::class,
        'audit-devices' => [Device::class, DeviceReader::class],
        'audit-companies' => Company::class,
        'audit-groups' => Group::class,
        'audit-rfid-tags' => RfidTag::class,
        'audit-rfid' => RfidAssignment::class,
        'audit-users' => User::class,
    ];

    private const CHANGES = ['created', 'updated', 'deleted', 'restored'];

    private const AUTH = [
        'auth.login' => 'Inicio de sesión',
        'auth.failed' => 'Intento fallido',
        'auth.logout' => 'Cierre de sesión',
    ];

    public static function includes(string $section): bool
    {
        return isset(self::CATALOGS[$section]) || in_array($section, ['audit', 'audit-logins', 'audit-roles'], true);
    }

    public static function query(string $section): Builder
    {
        $query = Activity::with('causer')->latest('id');

        return match ($section) {
            'audit' => $query,
            'audit-logins' => $query->whereIn('description', array_keys(self::AUTH)),
            'audit-roles' => $query->where(function (Builder $roles): void {
                $roles->where(fn (Builder $catalog) => $catalog->where('subject_type', (new Role)->getMorphClass())
                    ->whereIn('description', self::CHANGES))
                    ->orWhere(function (Builder $assignments): void {
                        // Existing user.saved entries store the previous list and the new single role.
                        $assignments->where('subject_type', (new User)->getMorphClass())
                            ->where('description', 'user.saved')
                            ->whereNotNull('properties->after->role')
                            ->where(fn (Builder $changed) => $changed->whereNull('properties->before->roles')
                                ->orWhereJsonLength('properties->before->roles', '!=', 1)
                                ->orWhereColumn('properties->before->roles[0]', '!=', 'properties->after->role'));
                    });
            }),
            default => $query->whereIn('subject_type', array_map(fn (string $class) => (new $class)->getMorphClass(), (array) self::CATALOGS[$section]))
                ->whereIn('description', $section === 'audit-users' ? [...self::CHANGES, 'admin.created', 'user.saved'] : self::CHANGES),
        };
    }

    public static function label(Activity $entry, string $section): string
    {
        $before = $entry->getProperty('before.active');
        $after = $entry->getProperty('after.active');

        return self::AUTH[$entry->description] ?? match ($entry->description) {
            'created', 'admin.created' => 'Alta',
            'deleted' => 'Baja',
            'restored' => 'Reactivación',
            'user.saved' => match (true) {
                $section === 'audit-roles' => $entry->getProperty('before.roles', []) ? 'Cambio de rol' : 'Asignación de rol',
                $entry->getProperty('before') === null => 'Alta',
                default => 'Cambio',
            },
            'updated' => match (true) {
                $before !== null && $after !== null && (bool) $before !== (bool) $after => $after ? 'Reactivación' : 'Baja',
                $entry->getProperty('before.revoked_at') === null && $entry->getProperty('after.revoked_at') !== null => 'Revocación',
                default => 'Cambio',
            },
            default => $entry->description,
        };
    }
}
