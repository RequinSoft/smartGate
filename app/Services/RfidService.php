<?php

namespace App\Services;

use App\Jobs\ProvisionRfid;
use App\Models\Device;
use App\Models\Person;
use App\Models\Provisioning;
use App\Models\RfidAssignment;
use App\Models\RfidTag;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\CompanyAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class RfidService
{
    /**
     * A tag belongs to a person, to a personal vehicle together with its person, or to a company vehicle alone.
     * Without a person there is no device user to attach the card to, so the assignment stays local.
     *
     * @param  array{id: string, code: string}|null  $expectedHikcentralIdentity
     */
    public function assign(string $number, ?int $personId, ?int $vehicleId, array $deviceIds, User $actor, ?array $expectedHikcentralIdentity = null, bool $requireAvailableVehicle = false): RfidAssignment
    {
        return $this->assignTag($number, $personId, $vehicleId, $deviceIds, $actor, $expectedHikcentralIdentity, false, $requireAvailableVehicle);
    }

    public function assignHikCentralVehicleTag(string $number, Vehicle $vehicle, User $actor): RfidAssignment
    {
        return $this->assignTag($number, null, $vehicle->id, [], $actor, null, true, false);
    }

    public function setVehicleResponsible(Vehicle $vehicle, int $personId, User $actor): void
    {
        DB::transaction(function () use ($vehicle, $personId, $actor): void {
            Gate::forUser($actor)->authorize('vehicles.edit');
            $access = app(CompanyAccess::class);
            $vehicle = $access->constrainVehicles(Vehicle::lockForUpdate(), $actor)->findOrFail($vehicle->id);
            if (! $vehicle->isPersonal()) {
                throw ValidationException::withMessages(['vehicleResponsibleId' => 'Solo los vehículos personales tienen una persona responsable.']);
            }
            $assignments = $vehicle->assignments()->whereNull('revoked_at')->with('tag')->lockForUpdate()->get();
            $changes = $assignments->filter(fn (RfidAssignment $assignment) => $assignment->person_id !== $personId);
            if ($assignments->isNotEmpty() && $changes->isEmpty()) {
                return;
            }
            Gate::forUser($actor)->authorize('rfid.assign');
            $person = $access->constrain(Person::lockForUpdate(), 'people.company_id', $actor)->find($personId);
            if (! $person || ! $person->active) {
                throw ValidationException::withMessages(['vehicleResponsibleId' => 'Seleccione una persona activa de una empresa autorizada.']);
            }
            if ($assignments->isEmpty()) {
                throw ValidationException::withMessages(['vehicleResponsibleId' => 'El vehículo no tiene una asignación RFID vigente. Asígnele primero un RFID.']);
            }
            foreach ($changes as $assignment) {
                if (($assignment->person_id !== null && ! $access->constrainAssignments(RfidAssignment::query(), $actor)->whereKey($assignment->id)->exists())
                    || ! $access->constrainRfidTags(RfidTag::query(), $actor)->whereKey($assignment->rfid_tag_id)->exists()) {
                    throw ValidationException::withMessages(['vehicleResponsibleId' => 'El vehículo tiene asignaciones RFID de otra empresa.']);
                }
                if ($assignment->provisionings()->exists()) {
                    throw ValidationException::withMessages(['vehicleResponsibleId' => 'El RFID tiene envíos registrados a equipos. Cambie su responsable mediante revocación y nueva asignación en RFID.']);
                }
            }
            foreach ($changes as $assignment) {
                $this->revoke($assignment->id);
            }
            foreach ($changes as $assignment) {
                try {
                    $this->assign($assignment->tag->number, $person->id, $vehicle->id, [], $actor);
                } catch (ValidationException $exception) {
                    throw ValidationException::withMessages(['vehicleResponsibleId' => array_merge(...array_values($exception->errors()))]);
                }
            }
        });
    }

    private function assignTag(string $number, ?int $personId, ?int $vehicleId, array $deviceIds, User $actor, ?array $expectedHikcentralIdentity, bool $hikcentralVehicleOnly, bool $requireAvailableVehicle): RfidAssignment
    {
        return DB::transaction(function () use ($number, $personId, $vehicleId, $deviceIds, $actor, $expectedHikcentralIdentity, $hikcentralVehicleOnly, $requireAvailableVehicle) {
            RfidTag::firstOrCreate(['number' => $number]);
            $tag = RfidTag::where('number', $number)->lockForUpdate()->firstOrFail();
            if ($tag->hikcentralVehicle && $tag->hikcentralVehicle->id !== $vehicleId) {
                throw ValidationException::withMessages(['number' => 'El RFID está reservado para un vehículo registrado en HikCentral.']);
            }
            $vehicle = $vehicleId === null ? null : Vehicle::lockForUpdate()->findOrFail($vehicleId);
            if ($vehicle && ! $vehicle->active && ! $hikcentralVehicleOnly) {
                throw ValidationException::withMessages(['vehicleId' => 'El vehículo está inactivo.']);
            }
            if ($requireAvailableVehicle && $vehicle && ($vehicle->assignments()->whereNull('revoked_at')->exists()
                || $vehicle->hikcentralRfidTag()->whereNull('removed_at')->exists())) {
                throw ValidationException::withMessages(['vehicleId' => 'El vehículo ya tiene un RFID asignado.']);
            }
            if ($vehicle && ! $hikcentralVehicleOnly && ! $vehicle->isPersonal() && ! $vehicle->isCompany()) {
                throw ValidationException::withMessages(['vehicleId' => 'Defina si el vehículo es personal o de la empresa antes de asignarle un RFID.']);
            }
            if ($personId === null && ! $vehicle?->isCompany() && ! $hikcentralVehicleOnly) {
                throw ValidationException::withMessages(['personId' => 'Seleccione una persona responsable; solo los vehículos de la empresa se asignan sin persona.']);
            }
            if ($personId !== null && $vehicle?->isCompany()) {
                throw ValidationException::withMessages(['personId' => 'Un vehículo de la empresa se asigna sin persona responsable.']);
            }
            if ($personId === null && $deviceIds !== []) {
                throw ValidationException::withMessages(['deviceIds' => 'Sin persona responsable la asignación es solo local; los equipos requieren un usuario.']);
            }
            $person = $personId === null ? null : Person::lockForUpdate()->findOrFail($personId);
            if ($person && ! $person->active) {
                throw ValidationException::withMessages(['personId' => 'La persona está inactiva.']);
            }
            if (! $actor->hasRole('Administrador')) {
                $access = app(CompanyAccess::class);
                if ($person && ! $access->canAccessCompany($actor, $person->company_id)) {
                    throw ValidationException::withMessages(['personId' => 'No tiene acceso a la empresa de la persona.']);
                }
                if ($vehicle?->isCompany() && ! $access->canAccessCompany($actor, $vehicle->company_id)) {
                    throw ValidationException::withMessages(['vehicleId' => 'No tiene acceso a la empresa del vehículo.']);
                }
                if ($vehicle?->isPersonal() && $person && ! $vehicle->assignments()
                    ->whereNull('revoked_at')->whereHas('person', fn ($query) => $query->where('company_id', $person->company_id))
                    ->exists() && $vehicle->assignments()->whereNull('revoked_at')->exists()) {
                    throw ValidationException::withMessages(['vehicleId' => 'El vehículo personal ya está vinculado a otra empresa.']);
                }
                if (! $access->constrainRfidTags(RfidTag::query(), $actor)->whereKey($tag->id)->exists()) {
                    throw ValidationException::withMessages(['number' => 'No tiene acceso al RFID seleccionado.']);
                }
            }
            if (RfidAssignment::where('active_tag_id', $tag->id)->exists()) {
                throw ValidationException::withMessages(['number' => 'El RFID ya tiene una asignación activa.']);
            }
            if ($tag->for_vehicles && $vehicle === null) {
                throw ValidationException::withMessages(['number' => 'Este RFID está reservado para vehículos; seleccione el vehículo al que pertenece.']);
            }
            if ($expectedHikcentralIdentity !== null && (
                ! $person
                || $person->hikcentral_id !== $expectedHikcentralIdentity['id']
                || $person->employee_number !== $expectedHikcentralIdentity['code']
                || $person->assignments()->where('rfid_tag_id', $tag->id)->exists()
            )) {
                throw ValidationException::withMessages(['number' => 'La identidad de HikCentral cambió o ya existe historial de la tarjeta con esta persona.']);
            }
            if ($tag->removed_at !== null) {
                throw ValidationException::withMessages(['number' => 'El RFID fue eliminado de HikCentral y está inactivo.']);
            }
            $history = RfidAssignment::where('rfid_tag_id', $tag->id)->pluck('id');
            if (Provisioning::whereIn('rfid_assignment_id', $history)->where('operation', 'delete')->where('status', '!=', 'applied')->exists()) {
                throw ValidationException::withMessages(['number' => 'Hay revocaciones pendientes en los dispositivos. No se puede reutilizar el RFID.']);
            }
            $assignmentCompanyId = $person?->company_id ?? $vehicle?->company_id;
            if ($tag->company_id !== null && $assignmentCompanyId !== null
                && $tag->company_id !== $assignmentCompanyId && ! $actor->hasRole('Administrador')) {
                throw ValidationException::withMessages(['number' => 'El RFID pertenece a otra empresa.']);
            }
            $devices = Device::whereIn('id', $deviceIds)->where('write_enabled', true)->get();
            if ($devices->count() !== count(array_unique($deviceIds))) {
                throw ValidationException::withMessages(['deviceIds' => 'Seleccione solamente dispositivos habilitados para escritura.']);
            }
            if (! $actor->hasRole('Administrador') && $devices->contains(fn (Device $device) => ! app(CompanyAccess::class)->canAccessCompany($actor, $device->company_id))) {
                throw ValidationException::withMessages(['deviceIds' => 'No tiene acceso a uno o más dispositivos seleccionados.']);
            }
            if ($assignmentCompanyId !== null && $tag->company_id !== $assignmentCompanyId) {
                $tag->update(['company_id' => $assignmentCompanyId]);
            }
            $assignment = RfidAssignment::create([
                'rfid_tag_id' => $tag->id, 'active_tag_id' => $tag->id,
                'person_id' => $personId, 'vehicle_id' => $vehicleId,
                'assigned_by' => $actor->id, 'assigned_at' => now(),
            ]);
            foreach ($devices as $device) {
                $provisioning = Provisioning::create([
                    'rfid_assignment_id' => $assignment->id, 'device_id' => $device->id, 'operation' => 'upsert',
                ]);
                ProvisionRfid::dispatch($provisioning->id)->afterCommit();
            }

            return $assignment;
        });
    }

    public function revoke(int $id): void
    {
        DB::transaction(function () use ($id) {
            $assignment = RfidAssignment::lockForUpdate()->findOrFail($id);
            if ($assignment->revoked_at) {
                throw ValidationException::withMessages(['number' => 'La asignación ya fue revocada.']);
            }
            $assignment->update(['revoked_at' => now(), 'active_tag_id' => null]);
            foreach (Provisioning::where('rfid_assignment_id', $id)->where('operation', 'upsert')->get() as $previous) {
                $provisioning = Provisioning::firstOrCreate([
                    'rfid_assignment_id' => $id, 'device_id' => $previous->device_id, 'operation' => 'delete',
                ]);
                ProvisionRfid::dispatch($provisioning->id)->afterCommit();
            }
        });
    }
}
