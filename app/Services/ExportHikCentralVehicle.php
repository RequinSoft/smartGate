<?php

namespace App\Services;

use App\Models\RfidTag;
use App\Models\Vehicle;
use App\Support\Settings;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class ExportHikCentralVehicle
{
    public function __construct(private HikCentralClient $client, private ApplyGroupStatus $groups) {}

    public function create(Vehicle $vehicle, RfidTag $tag): string
    {
        try {
            if (! preg_match('/\A[0-9]{1,32}\z/', $tag->number)) {
                throw new RuntimeException('El RFID debe contener entre 1 y 32 dígitos.');
            }
            $group = $this->groups->hikcentralVehicleGroup();
            if (! $group || $group->removed_at !== null) {
                throw new RuntimeException('Seleccione un grupo de vehículos vigente en Configuración > HikCentral.');
            }
            if (trim((string) (Settings::hikcentral()['user_id'] ?? '')) === '') {
                throw new RuntimeException('Configure el usuario de HikCentral (userId) en Configuración > HikCentral.');
            }

            // A previous timed-out request may already have created this person.
            foreach ($this->client->rows(config('hikvision.hikcentral.people_path')) as $person) {
                if (($person['personCode'] ?? null) !== $vehicle->plate) {
                    continue;
                }
                if (($person['personGivenName'] ?? null) !== $vehicle->plate
                    || ($person['personFamilyName'] ?? null) !== $vehicle->model
                    || ($person['orgIndexCode'] ?? null) !== $group->hikcentral_index_code
                    || ! is_string($person['personId'] ?? null) || trim($person['personId']) === '') {
                    throw new RuntimeException('La placa ya existe en HikCentral con datos diferentes o incompletos. Revise el registro antes de reintentar.');
                }

                $detail = $this->client->post(config('hikvision.hikcentral.person_info_path'), [
                    'personCode' => $vehicle->plate, 'appendInfo' => [6, 19],
                ]);
                if ((isset($detail['code']) && (! is_scalar($detail['code']) || (string) $detail['code'] !== '200'))
                    || ($detail['personCode'] ?? null) !== $vehicle->plate || ($detail['personId'] ?? null) !== $person['personId']
                    || ! is_array($detail['cards'] ?? null)
                    || ! collect($detail['cards'])->contains(fn ($card) => is_array($card) && ($card['cardNo'] ?? null) === $tag->number)) {
                    throw new RuntimeException('El registro existente en HikCentral no tiene el RFID seleccionado. Revise la tarjeta antes de reintentar.');
                }

                return $person['personId'];
            }

            $begin = now();

            return $this->client->createPerson([
                'personCode' => $vehicle->plate,
                'personGivenName' => $vehicle->plate,
                'personFamilyName' => $vehicle->model,
                'gender' => 0,
                'orgIndexCode' => $group->hikcentral_index_code,
                'cards' => [['cardNo' => $tag->number]],
                'beginTime' => $begin->toIso8601String(),
                'endTime' => $begin->copy()->addYears(10)->toIso8601String(),
            ]);
        } catch (ConnectionException|RuntimeException|ValidationException $exception) {
            throw ValidationException::withMessages([
                'hikcentral' => 'No se confirmó el alta del vehículo en HikCentral. '
                    .match (true) {
                        $exception instanceof ConnectionException => 'No se pudo conectar con el servidor.',
                        $exception instanceof ValidationException => 'HikCentral devolvió un catálogo de personas inválido.',
                        default => $exception->getMessage(),
                    }
                    .' El vehículo no se guardó en SmartGate; puede reintentar.',
            ]);
        }
    }
}
