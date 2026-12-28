<?php

namespace App\Services;

use App\Models\Group;
use App\Models\Vehicle;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

class ImportHikCentralVehicle
{
    public function __construct(private ApplyGroupStatus $status) {}

    public function import(array $row): void
    {
        $code = $row['orgIndexCode'] ?? null;
        if (! is_string($code) && ! is_int($code)) {
            return;
        }
        $group = Group::where('hikcentral_index_code', (string) $code)->whereNull('removed_at')->first();
        if (! $this->status->isInVehicleGroup($group)) {
            return;
        }

        Validator::make($row, [
            'personId' => 'required|string|max:255',
            'personName' => 'required|string|max:255',
            'personGivenName' => 'nullable|string|max:32',
            'personFamilyName' => 'nullable|string|max:100',
        ])->validate();
        $given = trim($row['personGivenName'] ?? '');
        $family = trim($row['personFamilyName'] ?? '');
        $plate = mb_strtoupper($given !== '' && $family !== '' ? $given : trim($row['personName']));
        Validator::make(['plate' => $plate], ['plate' => 'required|string|max:32'])->validate();
        $model = $given !== '' && $family !== '' ? $family : null;

        DB::transaction(function () use ($row, $plate, $model): void {
            $byId = Vehicle::withTrashed()->where('hikcentral_person_id', $row['personId'])->lockForUpdate()->first();
            $byPlate = Vehicle::withTrashed()->where('plate', $plate)->lockForUpdate()->first();
            if ($byId?->trashed() || $byPlate?->trashed()) {
                return;
            }
            if ($byId) {
                if ($byPlate && $byPlate->id !== $byId->id) {
                    throw new RuntimeException('La placa de HikCentral corresponde a otro vehículo en SmartGate.');
                }

                return;
            }
            if ($byPlate) {
                if ($byPlate->hikcentral_person_id !== null) {
                    throw new RuntimeException('La placa ya está vinculada a otra persona de HikCentral.');
                }
                $byPlate->update(['hikcentral_person_id' => $row['personId']]);

                return;
            }
            Vehicle::create([
                'hikcentral_person_id' => $row['personId'],
                'plate' => $plate,
                'model' => $model,
                'description' => $model ?? $plate,
            ]);
        });
    }
}
