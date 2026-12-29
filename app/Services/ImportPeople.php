<?php

namespace App\Services;

use App\Models\Group;
use App\Models\Person;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

class ImportPeople
{
    public function __construct(
        private HikCentralClient $client,
        private ImportHikCentralVehicle $vehicles,
        private ApplyGroupStatus $groups,
        private HikCentralCompanyAssignment $companies,
    ) {}

    public function run(): int
    {
        $count = 0;
        foreach ($this->client->rows(config('hikvision.hikcentral.people_path')) as $row) {
            if (is_int($row['orgIndexCode'] ?? null)) {
                $row['orgIndexCode'] = (string) $row['orgIndexCode'];
            }
            Validator::make($row, [
                'personId' => 'required|string|max:255',
                'personCode' => 'required|string|max:32',
                'personName' => 'required|string|max:255',
                'orgIndexCode' => 'nullable|string|max:255',
            ])->validate();
            DB::transaction(function () use ($row) {
                $this->vehicles->import($row);
                $person = Person::where('hikcentral_id', $row['personId'])->first();
                $byNumber = Person::where('employee_number', $row['personCode'])->first();
                if ($byNumber && (($person && $person->id !== $byNumber->id) || (! $person && $byNumber->hikcentral_id !== null))) {
                    throw new RuntimeException('Conflicto entre personId y personCode; revise el personal antes de continuar.');
                }
                $person ??= $byNumber ?? new Person;
                if ($person->exists && $person->employee_number !== $row['personCode']
                    && $person->assignments()->whereNull('revoked_at')->exists()) {
                    throw new RuntimeException('No se puede cambiar un número de empleado con RFID activo.');
                }
                $person->fill([
                    'hikcentral_id' => $row['personId'],
                    'employee_number' => $row['personCode'],
                    'name' => $row['personName'],
                    'department' => $row['orgIndexCode'] ?? null,
                ])->save();
                if (array_key_exists('orgIndexCode', $row)) {
                    $this->companies->observe($person, $row['orgIndexCode']);
                }
                $group = Group::where('hikcentral_index_code', $row['orgIndexCode'] ?? null)->whereNull('removed_at')->first();
                if ($group && $this->groups->isInVehicleGroup($group)) {
                    $previous = $person->group;
                    $person->update(['group_id' => $group->id]);
                    $this->groups->apply($person, $previous);
                }
            });
            $count++;
        }
        Audit::record('hikcentral.import.completed', properties: ['count' => $count]);

        return $count;
    }
}
