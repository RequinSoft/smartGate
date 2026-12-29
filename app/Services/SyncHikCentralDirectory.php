<?php

namespace App\Services;

use App\Exceptions\HikCentralResponseException;
use App\Models\DeviceReader;
use App\Models\Group;
use App\Models\HikCentralDevice;
use App\Models\HikCentralSync;
use App\Models\Movement;
use App\Models\Person;
use App\Models\RfidAssignment;
use App\Models\RfidTag;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\HikCentralEventTypes;
use App\Support\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class SyncHikCentralDirectory
{
    public function __construct(private HikCentralClient $client, private RfidService $rfid, private ApplyGroupStatus $status, private DeviceReaders $readers, private ImportHikCentralVehicle $vehicles, private HikCentralCompanyAssignment $companies, private EventSnapshots $snapshots) {}

    public function groups(): array
    {
        $rows = [];
        foreach ($this->client->rows(config('hikvision.hikcentral.groups_path')) as $row) {
            foreach (['orgIndexCode', 'parentOrgIndexCode'] as $key) {
                if (is_int($row[$key] ?? null)) {
                    $row[$key] = (string) $row[$key];
                }
            }
            Validator::make($row, [
                'orgIndexCode' => 'required|string|max:255',
                'orgName' => 'required|string|max:255',
                'parentOrgIndexCode' => 'nullable|string|max:255',
            ])->validate();
            $code = $row['orgIndexCode'];
            if (isset($rows[$code])) {
                throw new RuntimeException('HikCentral devolvió un grupo duplicado.');
            }
            $rows[$code] = $row;
        }

        $removed = 0;
        $groups = DB::transaction(function () use ($rows, &$removed) {
            $groups = [];
            foreach ($rows as $code => $row) {
                $groups[$code] = Group::updateOrCreate(
                    ['hikcentral_index_code' => $row['orgIndexCode']],
                    ['source' => 'hikcentral', 'name' => $row['orgName'], 'removed_at' => null],
                );
            }
            // An empty catalog is never valid (HikCentral always has a root), so it never inactivates everything.
            if ($rows !== []) {
                Group::whereNotNull('hikcentral_index_code')->whereNull('removed_at')
                    ->whereNotIn('id', array_map(fn (Group $group) => $group->id, $groups))
                    ->get()->each(function (Group $group) use (&$removed): void {
                        $group->update(['removed_at' => now()]);
                        $removed++;
                    });
            }
            $visited = [];
            foreach ($rows as $code => $row) {
                $branch = [];
                $parent = $this->parentCode($row);
                $cursor = $code;
                while ($cursor !== null && ! isset($visited[$cursor])) {
                    if (! isset($rows[$cursor]) || isset($branch[$cursor])) {
                        throw new RuntimeException('HikCentral devolvió una jerarquía de grupos incompleta o cíclica.');
                    }
                    $branch[$cursor] = true;
                    $cursor = $this->parentCode($rows[$cursor]);
                }
                $visited += $branch;
                $groups[$code]->update(['parent_id' => $parent === null ? null : $groups[$parent]->id]);
            }

            return $groups;
        });

        $linked = $deactivated = 0;
        foreach ($this->linkedPeople() as [$person, $row]) {
            $this->vehicles->import($row);
            $code = $row['orgIndexCode'] ?? null;
            if (array_key_exists('orgIndexCode', $row)) {
                if (is_int($code)) {
                    $code = (string) $code;
                }
                Validator::make(['orgIndexCode' => $code], ['orgIndexCode' => 'nullable|string|max:255'])->validate();
                $this->companies->observe($person, $code);
            }
            if ((is_string($code) || is_int($code)) && isset($groups[$code])
                && ($person->group_id === null || $person->group?->hikcentral_index_code !== null || $this->status->isInVehicleGroup($groups[$code]))
                && $person->group_id !== $groups[$code]->id) {
                $previous = $person->group;
                $person->update(['group_id' => $groups[$code]->id]);
                $deactivated += (int) $this->status->apply($person, $previous);
                $linked++;
            }
        }
        foreach ([$this->status->hikcentralInactiveGroup(), $this->status->hikcentralVehicleGroup()] as $deactivating) {
            if ($deactivating) {
                $deactivated += $this->status->applyToGroup($deactivating);
            }
        }

        return ['groups' => count($groups), 'linked' => $linked, 'deactivated' => $deactivated, 'removed' => $removed];
    }

    public function cards(User $actor): array
    {
        $linked = $skipped = $vehicleTags = $vehicleAssigned = $restored = 0;
        $seen = [];
        $read = 0;
        $removedTags = RfidTag::whereNotNull('removed_at')->pluck('id', 'number')->all();
        $hasVehicleGroup = $this->status->vehicleGroupIds() !== [];
        foreach ($this->linkedPeople() as [$person, $row]) {
            $vehicleEntry = $this->status->isInVehicleGroup($person->group);
            if ($person->employee_number !== ($row['personCode'] ?? null)) {
                // Not read, so keep its tags out of the removal check.
                foreach ($person->assignments()->with('tag')->get() as $assignment) {
                    $seen[$assignment->tag->number] = true;
                }
                $skipped++;

                continue;
            }
            // Inactive people are read only to detect cards deleted from HikCentral; nothing is assigned to them.
            $readOnly = ! $vehicleEntry && ! $person->active;
            $data = $this->client->post(config('hikvision.hikcentral.person_info_path'), [
                'personCode' => $person->employee_number,
                'appendInfo' => [6, 19],
            ]);
            Validator::make($row, ['personName' => 'nullable|string|max:255'])->validate();
            $hikcentralName = trim($row['personName'] ?? '');
            Validator::make($data, ['cards' => 'sometimes|array|list', 'cards.*.cardNo' => 'required|string|max:255'])->validate();
            if ((isset($data['code']) && (string) $data['code'] !== '200') || ($data['personCode'] ?? null) !== $person->employee_number
                || (isset($data['personId']) && $data['personId'] !== $person->hikcentral_id)) {
                throw new RuntimeException('HikCentral devolvió un detalle de tarjetas inválido o de otra persona.');
            }
            $read++;
            if ($readOnly) {
                $skipped++;
            }
            foreach (array_unique(array_column($data['cards'] ?? [], 'cardNo')) as $number) {
                if (! preg_match('/\A[0-9]{1,32}\z/', $number)) {
                    $skipped += (int) ! $readOnly;

                    continue;
                }
                $seen[$number] = true;
                if (isset($removedTags[$number])) {
                    RfidTag::whereKey($removedTags[$number])->first()?->update(['removed_at' => null]);
                    unset($removedTags[$number]);
                    $restored++;
                }
                if ($hikcentralName !== '') {
                    RfidTag::where('number', $number)->where(fn ($query) => $query
                        ->whereNull('hikcentral_name')->orWhere('hikcentral_name', '!=', $hikcentralName))
                        ->update(['hikcentral_name' => $hikcentralName]);
                }
                // Without a configured vehicle group there is no way to tell person cards apart.
                if (! $vehicleEntry && $hasVehicleGroup) {
                    RfidTag::where('number', $number)->where('for_vehicles', true)->first()?->update(['for_vehicles' => false]);
                }
                if ($readOnly) {
                    continue;
                }
                if ($vehicleEntry) {
                    $vehicleTags += (int) $this->registerVehicleTag($number);
                    if ($hikcentralName !== '') {
                        RfidTag::where('number', $number)->whereNull('hikcentral_name')->update(['hikcentral_name' => $hikcentralName]);
                    }
                    $vehicleAssigned += (int) $this->assignVehicleTag($number, $row, $actor);

                    continue;
                }
                $history = RfidAssignment::whereHas('tag', fn ($query) => $query->where('number', $number));
                $active = (clone $history)->whereNull('revoked_at')->first();
                if ($active?->person_id === $person->id) {
                    continue;
                }
                if ($active || $history->where('person_id', $person->id)->exists()) {
                    $skipped++;

                    continue;
                }
                try {
                    $this->rfid->assign($number, $person->id, null, [], $actor, expectedHikcentralIdentity: [
                        'id' => $row['personId'],
                        'code' => $row['personCode'],
                    ]);
                    if ($hikcentralName !== '') {
                        RfidTag::where('number', $number)->whereNull('hikcentral_name')->update(['hikcentral_name' => $hikcentralName]);
                    }
                    $linked++;
                } catch (ValidationException) {
                    $skipped++;
                }
            }
        }

        $removed = $read === 0 ? 0 : $this->inactivateRemovedTags($seen);

        return ['assigned' => $linked, 'skipped' => $skipped, 'vehicle_tags' => $vehicleTags, 'vehicle_assigned' => $vehicleAssigned,
            'removed' => $removed, 'restored' => $restored];
    }

    /**
     * Marks tags read from HikCentral and inactivates (revoking their current assignment) those no longer linked to anyone there.
     * Returns the number of tags inactivated.
     */
    private function inactivateRemovedTags(array $seen): int
    {
        foreach (array_chunk(array_map('strval', array_keys($seen)), 500) as $numbers) {
            RfidTag::whereIn('number', $numbers)->update(['hikcentral_seen_at' => now()]);
        }
        $removed = 0;
        RfidTag::whereNotNull('hikcentral_seen_at')->whereNull('removed_at')->with('activeAssignment')
            ->get()->each(function (RfidTag $tag) use ($seen, &$removed): void {
                if (isset($seen[$tag->number])) {
                    return;
                }
                if ($tag->activeAssignment) {
                    $this->rfid->revoke($tag->activeAssignment->id);
                }
                $tag->update(['removed_at' => now()]);
                $removed++;
            });

        return $removed;
    }

    /** Registers a card of the vehicle group as a vehicle-only tag. Returns true when the tag was created or newly marked. */
    private function registerVehicleTag(string $number): bool
    {
        $tag = RfidTag::firstOrCreate(['number' => $number], ['for_vehicles' => true]);
        if ($tag->wasRecentlyCreated) {
            return true;
        }
        if ($tag->for_vehicles) {
            return false;
        }
        $tag->update(['for_vehicles' => true]);

        return true;
    }

    /**
     * Links the tag to the active vehicle whose identity or plate matches the HikCentral record.
     * Tags already active, or previously revoked from that same vehicle, are left untouched.
     */
    private function assignVehicleTag(string $number, array $row, User $actor): bool
    {
        $candidates = array_unique(array_filter(array_map(
            fn ($value) => is_string($value) ? mb_strtoupper(trim($value)) : null,
            [$row['personName'] ?? null, $row['personCode'] ?? null],
        )));
        $vehicle = Vehicle::where('hikcentral_person_id', $row['personId'])->where('active', true)->first()
            ?? ($candidates === [] ? null : Vehicle::whereIn('plate', $candidates)->where('active', true)->first());
        if (! $vehicle || ($vehicle->hikcentral_person_id !== null && $vehicle->hikcentral_person_id !== $row['personId'])) {
            return false;
        }
        $history = RfidAssignment::whereHas('tag', fn ($query) => $query->where('number', $number));
        if ((clone $history)->whereNull('revoked_at')->exists() || $history->where('vehicle_id', $vehicle->id)->exists()) {
            return false;
        }
        try {
            $this->rfid->assignHikCentralVehicleTag($number, $vehicle, $actor);
        } catch (ValidationException) {
            return false;
        }

        return true;
    }

    public function photos(): array
    {
        $count = 0;
        $disk = Storage::disk('local');
        foreach ($this->linkedPeople() as [$person, $row]) {
            $photo = $row['personPhoto'] ?? null;
            $uri = $photo['picUri'] ?? $photo[0]['picUri'] ?? null;
            if (! is_string($uri) || $uri === '') {
                continue;
            }
            $contents = $this->client->photo($row['personId'], $uri);
            $image = @getimagesizefromstring($contents);
            $extension = match ($image[2] ?? null) {
                IMAGETYPE_JPEG => 'jpg',
                IMAGETYPE_PNG => 'png',
                default => throw new RuntimeException('HikCentral devolvió una foto que no es JPEG ni PNG.'),
            };
            $path = 'hikcentral-photos/'.$person->id.'/'.hash('sha256', $contents).'.'.$extension;
            $previous = $person->hikcentral_photo_path;
            if ($previous === $path && $disk->exists($path)) {
                continue;
            }
            if (! $disk->put($path, $contents)) {
                throw new RuntimeException('No se pudo guardar la foto de HikCentral.');
            }
            $person->update(['hikcentral_photo_path' => $path]);
            if ($previous && $previous !== $path) {
                $disk->delete($previous);
            }
            $count++;
        }

        return ['photos' => $count];
    }

    /**
     * Refreshes the HikCentral device catalog. New devices stay pending until an administrator adds them.
     */
    public function devices(): array
    {
        $rows = [];
        foreach ($this->client->rows(config('hikvision.hikcentral.devices_path')) as $row) {
            foreach (['acsDevIndexCode', 'acsDevPort', 'status'] as $key) {
                if (is_int($row[$key] ?? null)) {
                    $row[$key] = (string) $row[$key];
                }
            }
            Validator::make($row, [
                'acsDevIndexCode' => 'required|string|max:255',
                'acsDevName' => 'required|string|max:255',
                'acsDevIp' => 'nullable|ip',
                'acsDevPort' => 'nullable|integer|between:1,65535',
                'treatyType' => 'nullable|string|max:64',
                'acsDevCode' => 'nullable|string|max:128',
                'status' => 'nullable|string|max:8',
            ])->validate();
            if (isset($rows[$row['acsDevIndexCode']])) {
                throw new RuntimeException('HikCentral devolvió un dispositivo duplicado.');
            }
            $rows[$row['acsDevIndexCode']] = $row;
        }

        return DB::transaction(function () use ($rows): array {
            $new = 0;
            foreach ($rows as $code => $row) {
                $online = isset($row['status']) && $row['status'] !== '' ? $row['status'] === '1' : null;
                $entry = HikCentralDevice::firstOrNew(['index_code' => (string) $code]);
                $new += (int) ! $entry->exists;
                $entry->fill([
                    'name' => $row['acsDevName'],
                    'ip_address' => $row['acsDevIp'] ?? null,
                    'port' => isset($row['acsDevPort']) && $row['acsDevPort'] !== '' ? (int) $row['acsDevPort'] : null,
                    'treaty_type' => $row['treatyType'] ?? null,
                    'code' => $row['acsDevCode'] ?? null,
                    'online' => $online,
                    'removed_at' => null,
                ])->save();
                $entry->device?->update([
                    'ip_address' => $entry->ip_address,
                    'port' => $entry->port,
                    'serial' => $entry->code,
                    'type' => $entry->treaty_type,
                    'online' => $online,
                ]);
            }
            $missing = HikCentralDevice::whereNotIn('index_code', array_map('strval', array_keys($rows)));
            (clone $missing)->whereNull('device_id')->delete();
            $missing->whereNull('removed_at')->update(['removed_at' => now()]);

            return [
                'devices' => count($rows),
                'new' => $new,
                'pending' => HikCentralDevice::whereNull('device_id')->count(),
            ];
        });
    }

    /**
     * Reads the selected event types, only for doors of devices already added to SmartGate, and records them as movements.
     * A catch-up passes an explicit start to re-read a wider window regardless of the saved progress.
     */
    public function events(HikCentralSync $sync, ?CarbonImmutable $catchUpFrom = null): array
    {
        $types = HikCentralEventTypes::selected();
        if ($types === []) {
            throw new RuntimeException('Seleccione al menos un tipo de evento de HikCentral.');
        }
        $devices = HikCentralDevice::whereNotNull('device_id')->with('device')->get()->keyBy('index_code');
        $doors = [];
        if ($devices->isNotEmpty()) {
            foreach ($this->client->rows(config('hikvision.hikcentral.doors_path')) as $row) {
                foreach (['doorIndexCode', 'acsDevIndexCode'] as $key) {
                    if (is_int($row[$key] ?? null)) {
                        $row[$key] = (string) $row[$key];
                    }
                }
                Validator::make($row, ['doorIndexCode' => 'required|string|max:255', 'acsDevIndexCode' => 'required|string|max:255'])->validate();
                if ($device = $devices->get($row['acsDevIndexCode'])?->device) {
                    $doors[$row['doorIndexCode']] = $device;
                }
            }
        }
        if ($doors === []) {
            return ['events' => 0, 'doors' => 0];
        }

        // Devices upload buffered events late, so each run re-reads a short overlap; duplicates are ignored.
        $until = CarbonImmutable::now()->subMinute()->startOfSecond();
        $from = $catchUpFrom ?? ($sync->synced_until?->subMinutes(15) ?? $until->subDay())->max($until->subDays(7));
        $timezone = Settings::timezone();
        $people = [];
        $new = 0;
        $rejected = [];
        for ($start = $from; $start->lt($until); $start = $end) {
            $end = $start->addDay()->min($until);
            foreach (array_diff($types, $rejected) as $type) {
                foreach (array_chunk(array_keys($doors), 100) as $codes) {
                    $filters = [
                        'startTime' => $start->setTimezone($timezone)->format('Y-m-d\TH:i:sP'),
                        'endTime' => $end->setTimezone($timezone)->format('Y-m-d\TH:i:sP'),
                        'eventType' => $type,
                        'doorIndexCodes' => array_map('strval', $codes),
                    ];
                    try {
                        foreach ($this->client->rows(config('hikvision.hikcentral.events_path'), $filters) as $row) {
                            $new += (int) $this->recordEvent($row, $doors, $people);
                        }
                    } catch (HikCentralResponseException $exception) {
                        // Some HikCentral versions reject codes from the public catalog; skip them instead of failing the run.
                        if (! $exception->rejectedEventType()) {
                            throw $exception;
                        }
                        $rejected[] = $type;

                        continue 2;
                    }
                }
            }
        }
        $sync->update(['synced_until' => $until]);

        return ['events' => $new, 'doors' => count($doors), 'rejected' => count($rejected), 'rejected_types' => array_values($rejected)];
    }

    private function recordEvent(array $row, array $doors, array &$people): bool
    {
        foreach (['doorIndexCode', 'personId', 'readerIndexCode', 'cardNo'] as $key) {
            if (is_int($row[$key] ?? null)) {
                $row[$key] = (string) $row[$key];
            }
        }
        Validator::make($row, [
            'eventType' => 'required|integer',
            'eventTime' => 'required|date',
            'doorIndexCode' => 'required|string|max:255',
            'doorName' => 'nullable|string|max:255',
            'personId' => 'nullable|string|max:255',
            'readerIndexCode' => 'nullable|string|max:255',
            'cardNo' => 'nullable|string|max:255',
        ])->validate();
        $device = $doors[$row['doorIndexCode']] ?? null;
        if (! $device) {
            return false;
        }
        $time = CarbonImmutable::parse($row['eventTime'])->utc();
        $card = preg_match('/\A[0-9]{1,32}\z/', $row['cardNo'] ?? '') ? $row['cardNo'] : null;
        $personKey = $row['personId'] ?? '';
        $person = in_array($personKey, ['', '-1', '0'], true) ? null
            : (($people[$personKey] ??= Person::where('hikcentral_id', $personKey)->first() ?? false) ?: null);
        $assignment = $card ? RfidAssignment::whereHas('tag', fn ($query) => $query->where('number', $card))
            ->where('assigned_at', '<=', $time)
            ->where(fn ($query) => $query->whereNull('revoked_at')->orWhere('revoked_at', '>', $time))
            ->first() : null;
        unset($row['picUri']);
        $reader = $this->readers->seen($device, $row['readerIndexCode'] ?? null, $time,
            is_string($row['readerName'] ?? null) ? $row['readerName'] : null, $row['doorIndexCode'], $row['doorName'] ?? null);

        $movement = Movement::firstOrCreate([
            'device_id' => $device->id,
            // HikCentral reports eventId -1, so identify events by their content.
            'external_id' => 'hikcentral:'.hash('sha256', implode('|', [
                $row['eventType'], $time->toIso8601String(), $personKey, $row['doorIndexCode'], $row['readerIndexCode'] ?? '', $card ?? '',
            ])),
        ], [
            'device_reader_id' => $reader?->id,
            'rfid_assignment_id' => $assignment?->id,
            'person_id' => $person?->id ?? $assignment?->person_id,
            'vehicle_id' => $assignment?->vehicle_id,
            'card_number' => $card,
            'employee_number' => $person?->employee_number,
            'event_type' => (string) $row['eventType'],
            'direction' => DeviceReader::directionFor($device, $reader),
            'location' => implode(' · ', array_filter([$device->location, $row['doorName'] ?? null])),
            'occurred_at' => $time,
            'received_at' => now(),
            'payload' => $row,
        ]);
        if ($movement->wasRecentlyCreated) {
            $this->snapshots->attach($movement);
        }

        return $movement->wasRecentlyCreated;
    }

    private function linkedPeople(): iterable
    {
        foreach ($this->client->rows(config('hikvision.hikcentral.people_path')) as $row) {
            Validator::make($row, ['personId' => 'required|string|max:255'])->validate();
            $person = Person::with('group')->where('hikcentral_id', $row['personId'])->first();
            if ($person && $person->hikcentral_id === $row['personId']) {
                yield [$person, $row];
            }
        }
    }

    private function parentCode(array $row): ?string
    {
        $parent = $row['parentOrgIndexCode'] ?? null;

        return in_array($parent, [null, '', '0', '-1'], true) ? null : $parent;
    }
}
