<?php

namespace App\Services;

use App\Models\Group;
use App\Models\Person;
use App\Support\Settings;

class ApplyGroupStatus
{
    public function __construct(private RfidService $rfid) {}

    public const HIKCENTRAL_SETTING = 'hikcentral_inactive_group';

    /** HikCentral group whose "people" are vehicles: they stay inactive and their cards become vehicle tags. */
    public const HIKCENTRAL_VEHICLE_SETTING = 'hikcentral_vehicle_group';

    /**
     * Deactivates people in a "baja" group or in the vehicle group (revoking their active RFID) and
     * reactivates them only when they leave such a group.
     * Returns true when the person was deactivated.
     */
    public function apply(Person $person, ?Group $previousGroup): bool
    {
        $group = $person->group_id ? Group::find($person->group_id) : null;

        if ($this->isInBajaGroup($group)) {
            return $this->deactivate($person);
        }
        if ($this->isInBajaGroup($previousGroup) && ! $person->active) {
            $person->active = true;
            $person->save();
        }

        return false;
    }

    public function hikcentralInactiveGroup(): ?Group
    {
        $code = $this->inactiveCode();

        return $code === null ? null : Group::where('hikcentral_index_code', $code)->first();
    }

    public function hikcentralVehicleGroup(): ?Group
    {
        $code = $this->settingCode(self::HIKCENTRAL_VEHICLE_SETTING);

        return $code === null ? null : Group::where('hikcentral_index_code', $code)->first();
    }

    public function isInVehicleGroup(?Group $group): bool
    {
        $code = $this->settingCode(self::HIKCENTRAL_VEHICLE_SETTING);
        $seen = [];
        while ($code !== null && $group && ! isset($seen[$group->id])) {
            if ($group->hikcentral_index_code === $code) {
                return true;
            }
            $seen[$group->id] = true;
            $group = $group->parent;
        }

        return false;
    }

    /** IDs of the vehicle group and its subgroups; empty when no vehicle group is configured. */
    public function vehicleGroupIds(): array
    {
        $group = $this->hikcentralVehicleGroup();

        return $group ? $this->descendantIds($group) : [];
    }

    /**
     * Returns the number of people deactivated in the group and its subgroups.
     */
    public function applyToGroup(Group $group): int
    {
        if (! $this->isInBajaGroup($group)) {
            return 0;
        }

        $count = 0;
        Person::whereIn('group_id', $this->descendantIds($group))
            ->where(fn ($query) => $query->where('active', true)->orWhereHas('assignments', fn ($q) => $q->whereNull('revoked_at')))
            ->each(function (Person $person) use (&$count): void {
                $count += (int) $this->deactivate($person);
            });

        return $count;
    }

    private function descendantIds(Group $group): array
    {
        $groupIds = [$group->id];
        $frontier = [$group->id];
        while ($frontier !== []) {
            $children = Group::whereIn('parent_id', $frontier)->pluck('id')->all();
            $frontier = array_values(array_diff($children, $groupIds));
            $groupIds = array_merge($groupIds, $frontier);
        }

        return $groupIds;
    }

    private function isInBajaGroup(?Group $group): bool
    {
        if ($this->isInVehicleGroup($group)) {
            return true;
        }
        $seen = [];
        $inactiveCode = $this->inactiveCode();
        $hikcentral = false;
        while ($group && ! isset($seen[$group->id])) {
            if ($inactiveCode !== null && $group->hikcentral_index_code === $inactiveCode) {
                return true;
            }
            // Name-based "BAJA" groups apply only to local groups, never under a HikCentral group.
            $hikcentral = $hikcentral || $group->hikcentral_index_code !== null;
            if (! $hikcentral && $group->isBaja()) {
                return true;
            }
            $seen[$group->id] = true;
            $group = $group->parent;
        }

        return false;
    }

    private function inactiveCode(): ?string
    {
        return $this->settingCode(self::HIKCENTRAL_SETTING);
    }

    private function settingCode(string $key): ?string
    {
        $code = Settings::get($key);

        return $code === null || $code === '' ? null : $code;
    }

    private function deactivate(Person $person): bool
    {
        $changed = false;
        foreach ($person->assignments()->whereNull('revoked_at')->pluck('id') as $assignmentId) {
            $this->rfid->revoke($assignmentId);
            $changed = true;
        }

        if ($person->active) {
            $person->active = false;
            $person->save();
            $changed = true;
        }

        return $changed;
    }
}
