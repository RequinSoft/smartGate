<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class CompanyAccess
{
    /**
     * A null result means unrestricted access; an empty list means no company access.
     *
     * @return list<int>|null
     */
    public function companyIds(User $user): ?array
    {
        if ($user->hasRole('Administrador')) {
            return null;
        }

        $roleIds = $user->roles()->pluck('roles.id');

        return DB::table('company_role')->whereIn('role_id', $roleIds)->pluck('company_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    public function constrain(Builder $query, string $column, User $user): Builder
    {
        $companyIds = $this->companyIds($user);

        return $companyIds === null ? $query : $query->whereIn($column, $companyIds);
    }

    public function canAccessCompany(User $user, ?int $companyId): bool
    {
        $companyIds = $this->companyIds($user);

        return $companyIds === null || ($companyId !== null && in_array($companyId, $companyIds, true));
    }

    public function constrainMovements(Builder $query, User $user): Builder
    {
        $companyIds = $this->companyIds($user);

        return $companyIds === null ? $query : $query->whereHas('device', fn (Builder $devices) => $devices->whereIn('devices.company_id', $companyIds));
    }

    public function constrainVehicles(Builder $query, User $user): Builder
    {
        $companyIds = $this->companyIds($user);
        if ($companyIds === null) {
            return $query;
        }

        return $query->where(function (Builder $vehicles) use ($companyIds): void {
            $vehicles->where(function (Builder $companyVehicle) use ($companyIds): void {
                $companyVehicle->where('vehicles.ownership', 'company')->whereIn('vehicles.company_id', $companyIds);
            })->orWhere(function (Builder $personalVehicle) use ($companyIds): void {
                $personalVehicle->where('vehicles.ownership', 'personal')
                    ->whereHas('assignments', fn (Builder $assignments) => $assignments->whereNull('revoked_at')
                        ->whereNotNull('person_id')
                        ->whereHas('person', fn (Builder $people) => $people->whereIn('people.company_id', $companyIds)));
            });
        });
    }

    public function constrainAssignments(Builder $query, User $user): Builder
    {
        $companyIds = $this->companyIds($user);
        if ($companyIds === null) {
            return $query;
        }

        return $query->where(function (Builder $assignments) use ($companyIds): void {
            $assignments->whereHas('person', fn (Builder $people) => $people->whereIn('people.company_id', $companyIds))
                ->orWhereHas('vehicle', fn (Builder $vehicles) => $vehicles
                    ->where('vehicles.ownership', 'company')
                    ->whereIn('vehicles.company_id', $companyIds));
        });
    }

    public function constrainGroups(Builder $query, User $user): Builder
    {
        $companyIds = $this->companyIds($user);

        return $companyIds === null ? $query : $query->whereHas('people', fn (Builder $people) => $people->whereIn('people.company_id', $companyIds));
    }

    public function constrainRfidTags(Builder $query, User $user): Builder
    {
        $companyIds = $this->companyIds($user);
        if ($companyIds === null) {
            return $query;
        }

        return $query->where(function (Builder $tags) use ($companyIds, $user): void {
            $tags->whereIn('rfid_tags.company_id', $companyIds)
                ->orWhereHas('activeAssignment', fn (Builder $assignments) => $this->constrainAssignments($assignments, $user));
        });
    }
}
