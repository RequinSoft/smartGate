<?php

namespace App\Support;

use App\Models\Area;
use App\Models\AreaReaderAssignment;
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
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;

class AuditLog
{
    private const CATALOGS = [
        'audit-people' => Person::class,
        'audit-vehicles' => Vehicle::class,
        'audit-devices' => [Device::class, DeviceReader::class, AreaReaderAssignment::class],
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

    public static function query(string $section, ?User $user = null): Builder
    {
        $query = Activity::with('causer')->latest('id');
        $user ??= auth()->user();
        foreach (User::hiddenEmails() as $hiddenEmail) {
            $hiddenId = User::whereRaw('LOWER(email) = ?', [$hiddenEmail])->value('id');
            if ($hiddenId !== null) {
                $emailExpression = match (DB::connection()->getDriverName()) {
                    'sqlite' => "LOWER(json_extract(properties, '$.email'))",
                    'mysql' => "LOWER(JSON_UNQUOTE(JSON_EXTRACT(properties, '$.email')))",
                    'pgsql' => "LOWER(properties->>'email')",
                    default => null,
                };
                $query->where(fn (Builder $activities) => $activities->whereNull('causer_id')->orWhere('causer_id', '!=', $hiddenId))
                    ->where(fn (Builder $activities) => $activities->whereNull('subject_type')
                        ->orWhere('subject_type', '!=', (new User)->getMorphClass())
                        ->orWhere('subject_id', '!=', $hiddenId));
                $query->where(fn (Builder $activities) => $activities->where('description', '!=', 'auth.failed')
                    ->orWhere($emailExpression
                        ? fn (Builder $failed) => $failed->whereRaw("$emailExpression IS NULL")->orWhereRaw("$emailExpression <> ?", [$hiddenEmail])
                        : fn (Builder $failed) => $failed->whereNull('properties->email')->orWhere('properties->email', '!=', $hiddenEmail)));
            }
        }

        $query = match ($section) {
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

        return $user instanceof User ? self::constrainToCompanies($query, $section, $user) : $query;
    }

    private static function constrainToCompanies(Builder $query, string $section, User $user): Builder
    {
        $companyIds = app(CompanyAccess::class)->companyIds($user);
        if ($companyIds === null) {
            return $query;
        }
        if ($companyIds === []) {
            return $query->whereRaw('1 = 0');
        }

        $allowedRoleIds = DB::table('company_role')->whereIn('company_id', $companyIds)->select('role_id');
        $unallowedRoleIds = DB::table('company_role')->whereNotIn('company_id', $companyIds)->select('role_id');
        $userIds = User::whereHas('roles', fn (Builder $roles) => $roles->whereIn('roles.id', $allowedRoleIds))
            ->whereDoesntHave('roles', fn (Builder $roles) => $roles->whereIn('roles.id', $unallowedRoleIds))
            ->select('users.id');
        $peopleIds = Person::whereIn('company_id', $companyIds)->select('people.id');
        $vehicleIds = app(CompanyAccess::class)->constrainVehicles(Vehicle::withTrashed(), $user)->select('vehicles.id');
        $deviceIds = Device::whereIn('company_id', $companyIds)->select('devices.id');
        $companyIdsQuery = Company::whereIn('id', $companyIds)->select('companies.id');
        $groupIds = app(CompanyAccess::class)->constrainGroups(Group::query(), $user)->select('groups.id');
        $assignmentIds = app(CompanyAccess::class)->constrainAssignments(RfidAssignment::query(), $user)->select('rfid_assignments.id');
        $tagIds = app(CompanyAccess::class)->constrainRfidTags(RfidTag::query(), $user)->select('rfid_tags.id');
        $deviceReaderIds = DeviceReader::whereHas('device', fn (Builder $devices) => $devices->whereIn('devices.company_id', $companyIds))->select('device_readers.id');
        $areaIds = Area::whereIn('company_id', $companyIds)->select('areas.id');
        $readerAssignmentIds = AreaReaderAssignment::whereIn('company_id', $companyIds)->select('area_reader_assignments.id');
        $roleIds = Role::query()->whereIn('id', $allowedRoleIds)->whereNotIn('id', $unallowedRoleIds)->select('roles.id');

        if ($section === 'audit') {
            return $query->where(function (Builder $activities) use (
                $peopleIds, $vehicleIds, $deviceIds, $companyIdsQuery, $groupIds, $assignmentIds, $tagIds, $deviceReaderIds, $areaIds, $readerAssignmentIds, $userIds, $roleIds
            ): void {
                foreach ([
                    [Person::class, $peopleIds],
                    [Vehicle::class, $vehicleIds],
                    [Device::class, $deviceIds],
                    [DeviceReader::class, $deviceReaderIds],
                    [Area::class, $areaIds],
                    [AreaReaderAssignment::class, $readerAssignmentIds],
                    [Company::class, $companyIdsQuery],
                    [Group::class, $groupIds],
                    [RfidAssignment::class, $assignmentIds],
                    [RfidTag::class, $tagIds],
                    [User::class, $userIds],
                    [Role::class, $roleIds],
                ] as [$class, $ids]) {
                    $activities->orWhere(fn (Builder $subject) => $subject
                        ->where('subject_type', (new $class)->getMorphClass())
                        ->whereIn('subject_id', $ids));
                }
                $activities->orWhere(fn (Builder $authEvents) => $authEvents->whereIn('causer_id', $userIds)
                    ->whereIn('description', ['auth.login', 'auth.logout']))
                    ->orWhere(fn (Builder $failed) => $failed->where('description', 'auth.failed')
                        ->whereIn('properties->email', User::whereIn('id', $userIds)->select('email')));
            });
        }

        if ($section === 'audit-logins') {
            return $query->where(function (Builder $activities) use ($userIds): void {
                $activities->whereIn('causer_id', $userIds)
                    ->orWhere(fn (Builder $failed) => $failed->where('description', 'auth.failed')
                        ->whereIn('properties->email', User::whereIn('id', $userIds)->select('email')));
            });
        }

        return match ($section) {
            'audit-people' => $query->whereIn('subject_id', $peopleIds),
            'audit-vehicles' => $query->whereIn('subject_id', $vehicleIds),
            'audit-devices' => $query->where(function (Builder $subjects) use ($deviceIds, $deviceReaderIds, $readerAssignmentIds): void {
                $subjects->where(fn (Builder $devices) => $devices->where('subject_type', (new Device)->getMorphClass())->whereIn('subject_id', $deviceIds))
                    ->orWhere(fn (Builder $readers) => $readers->where('subject_type', (new DeviceReader)->getMorphClass())->whereIn('subject_id', $deviceReaderIds))
                    ->orWhere(fn (Builder $assignments) => $assignments->where('subject_type', (new AreaReaderAssignment)->getMorphClass())->whereIn('subject_id', $readerAssignmentIds));
            }),
            'audit-companies' => $query->whereIn('subject_id', $companyIdsQuery),
            'audit-groups' => $query->whereIn('subject_id', $groupIds),
            'audit-rfid-tags' => $query->whereIn('subject_id', $tagIds),
            'audit-rfid' => $query->whereIn('subject_id', $assignmentIds),
            'audit-users' => $query->whereIn('subject_id', $userIds),
            'audit-roles' => $query->where(function (Builder $subjects) use ($userIds, $roleIds): void {
                $subjects->where(fn (Builder $roles) => $roles->where('subject_type', (new Role)->getMorphClass())->whereIn('subject_id', $roleIds))
                    ->orWhere(fn (Builder $users) => $users->where('subject_type', (new User)->getMorphClass())->whereIn('subject_id', $userIds));
            }),
            default => $query,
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
