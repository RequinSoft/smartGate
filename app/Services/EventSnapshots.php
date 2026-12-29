<?php

namespace App\Services;

use App\Models\Camera;
use App\Models\CameraDoor;
use App\Models\EventSnapshot;
use App\Models\Movement;
use App\Support\HikCentralEventTypes;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Photos taken when HikCentral notifies an access event, later attached to the movement read by the synchronization.
 */
class EventSnapshots
{
    /** A notification older than this would photograph a lane the subject already left. */
    public const MAX_DELAY_SECONDS = 30;

    /** Notification and event log carry the device time of the same reading. */
    private const MATCH_SECONDS = 3;

    public const STATUS_KEY = 'hikcentral_last_event_notification';

    public function __construct(private CameraClient $client) {}

    /**
     * Takes the photos for the events of a HikCentral `OnEventNotify` payload.
     */
    public function handle(array $payload): void
    {
        $types = HikCentralEventTypes::selected();
        foreach (array_slice((array) data_get($payload, 'params.events', []), 0, 50) as $event) {
            $door = data_get($event, 'srcIndex');
            $type = data_get($event, 'eventType');
            $time = data_get($event, 'happenTime');
            if (! is_scalar($door) || ! is_scalar($type) || ! is_string($time) || ! in_array((int) $type, $types, true)) {
                continue;
            }
            try {
                $time = CarbonImmutable::parse($time)->utc();
            } catch (Throwable) {
                continue;
            }
            $delay = (int) round($time->diffInSeconds(now(), false));
            Cache::forever(self::STATUS_KEY, ['received_at' => now()->toIso8601String(), 'delay' => $delay]);
            if (abs($delay) > self::MAX_DELAY_SECONDS) {
                continue;
            }
            $card = null;
            foreach (['data.ExtEventCardNo', 'data.cardNo', 'data.CardNo'] as $key) {
                $value = data_get($event, $key);
                if (is_scalar($value) && preg_match('/\A[0-9]{1,32}\z/', (string) $value) && (string) $value !== '0') {
                    $card = (string) $value;
                    break;
                }
            }
            $cameras = Camera::where('active', true)->whereHas('doors', fn ($query) => $query->where('door_index_code', (string) $door))->get();
            foreach ($cameras as $camera) {
                $this->capture($camera, CameraDoor::where('camera_id', $camera->id)->where('door_index_code', (string) $door)->firstOrFail(), $time, $card);
            }
        }
    }

    public function attach(Movement $movement): void
    {
        $door = $movement->payload['doorIndexCode'] ?? null;
        if (! is_scalar($door)) {
            return;
        }
        EventSnapshot::whereNull('movement_id')->whereNotNull('path')
            ->where('device_id', $movement->device_id)->where('door_index_code', (string) $door)
            ->whereBetween('event_time', [$movement->occurred_at->subSeconds(self::MATCH_SECONDS), $movement->occurred_at->addSeconds(self::MATCH_SECONDS)])
            ->when($movement->card_number, fn ($query, $card) => $query->where(fn ($query) => $query->whereNull('card_number')->orWhere('card_number', $card)))
            ->get()
            ->sortBy(fn (EventSnapshot $snapshot) => abs($snapshot->event_time->getTimestamp() - $movement->occurred_at->getTimestamp()))
            // One photo per camera.
            ->unique('camera_id')
            ->each(function (EventSnapshot $snapshot) use ($movement): void {
                if (! EventSnapshot::where('movement_id', $movement->id)->where('camera_id', $snapshot->camera_id)->exists()) {
                    $snapshot->update(['movement_id' => $movement->id]);
                }
            });
    }

    private function capture(Camera $camera, CameraDoor $door, CarbonImmutable $time, ?string $card): void
    {
        // HikCentral retries notifications; the unique key keeps a single photo per camera and reading.
        $key = hash('sha256', implode('|', [$camera->id, $door->door_index_code, $time->toIso8601String(), $card ?? '']));
        $snapshot = EventSnapshot::createOrFirst(['event_key' => $key], [
            'camera_id' => $camera->id, 'camera_name' => $camera->name, 'device_id' => $door->device_id,
            'door_index_code' => $door->door_index_code, 'card_number' => $card, 'event_time' => $time,
        ]);
        if (! $snapshot->wasRecentlyCreated) {
            return;
        }
        try {
            $image = $this->client->snapshot($camera);
            $path = 'event-snapshots/'.$time->format('Y/m/d').'/'.Str::uuid().'.jpg';
            if (! Storage::disk('local')->put($path, $image)) {
                throw new \RuntimeException('No se pudo guardar la fotografía.');
            }
        } catch (Throwable $exception) {
            $snapshot->delete();
            // Query update: routine capture state is not an audited configuration change.
            Camera::whereKey($camera->id)->update(['last_error' => Str::limit($exception->getMessage(), 250)]);
            report($exception);

            return;
        }
        $snapshot->update(['path' => $path, 'captured_at' => now()]);
        Camera::whereKey($camera->id)->update(['last_error' => null, 'last_capture_at' => now()]);

        // The synchronization may have recorded the event before the photo was ready.
        Movement::where('device_id', $door->device_id)
            ->whereBetween('occurred_at', [$time->subSeconds(self::MATCH_SECONDS), $time->addSeconds(self::MATCH_SECONDS)])
            ->orderBy('occurred_at')->get()->each(fn (Movement $movement) => $this->attach($movement));
    }
}
