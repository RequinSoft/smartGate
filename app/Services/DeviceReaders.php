<?php

namespace App\Services;

use App\Models\Device;
use App\Models\DeviceReader;
use Carbon\CarbonImmutable;

class DeviceReaders
{
    public function seen(Device $device, ?string $externalId, CarbonImmutable $at, ?string $name = null, ?string $doorIndexCode = null, ?string $doorName = null): ?DeviceReader
    {
        if ($externalId === null || $externalId === '' || $externalId === '-1') {
            return null;
        }
        $reader = DeviceReader::firstOrCreate(['device_id' => $device->id, 'external_id' => $externalId], [
            'name' => $name, 'door_index_code' => $doorIndexCode, 'door_name' => $doorName,
            'direction' => DeviceReader::guessDirection($name), 'last_seen_at' => $at,
        ]);
        $changes = array_filter([
            'name' => $name !== null && $name !== $reader->name ? $name : null,
            'door_index_code' => $doorIndexCode !== null && $doorIndexCode !== $reader->door_index_code ? $doorIndexCode : null,
            'door_name' => $doorName !== null && $doorName !== $reader->door_name ? $doorName : null,
            'last_seen_at' => ! $reader->last_seen_at || $reader->last_seen_at->lt($at) ? $at : null,
        ]);
        if ($changes !== []) {
            // Discovery details are not audited; only manual direction changes are.
            DeviceReader::whereKey($reader->id)->update($changes);
            $reader->forceFill($changes)->syncOriginal();
        }

        return $reader;
    }
}
