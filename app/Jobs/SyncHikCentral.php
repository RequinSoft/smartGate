<?php

namespace App\Jobs;

use App\Models\HikCentralSync;
use App\Models\User;
use App\Services\ImportPeople;
use App\Services\SyncHikCentralDirectory;
use App\Support\Audit;
use App\Support\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class SyncHikCentral implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $maxExceptions = 1;

    public int $timeout = 1800;

    public int $uniqueFor = 3600;

    /**
     * @param  int|null  $catchUpDays  Re-reads only events since 00:00 of this many days ago, as a safety net for late uploads.
     */
    public function __construct(public bool $manual = false, public ?int $catchUpDays = null)
    {
        // A catch-up waits for a running sync instead of being discarded; a real failure still stops it at the first exception.
        if ($catchUpDays !== null) {
            $this->tries = 30;
        }
    }

    public function uniqueId(): string
    {
        return $this->catchUpDays === null ? 'sync' : 'catch-up';
    }

    public function middleware(): array
    {
        $overlapping = (new WithoutOverlapping('hikcentral-import'))->shared()->expireAfter(1860);

        return [$this->catchUpDays === null ? $overlapping->dontRelease() : $overlapping->releaseAfter(60)];
    }

    public static function dispatchDue(): void
    {
        if (HikCentralSync::enabled()->where('interval_minutes', '>', 0)->get()->contains(fn (HikCentralSync $sync) => $sync->isDue())) {
            self::dispatch();
        }
    }

    public static function dispatchEventsCatchUp(int $days): void
    {
        if (HikCentralSync::enabled()->where('interval_minutes', '>', 0)->whereKey('events')->exists()) {
            self::dispatch(catchUpDays: $days);
        }
    }

    public function handle(ImportPeople $people, SyncHikCentralDirectory $directory): void
    {
        $failed = [];
        foreach (HikCentralSync::RESOURCES as $resource => $label) {
            $sync = HikCentralSync::query()->findOrFail($resource);
            if ($this->catchUpDays !== null) {
                if ($resource !== 'events' || ! $sync->enabled || $sync->interval_minutes <= 0) {
                    continue;
                }
            } elseif (! $sync->enabled || (! $this->manual && ! $sync->isDue())) {
                continue;
            }
            $sync->update(['last_started_at' => now()]);
            $context = ['resource' => $resource, 'manual' => $this->manual, 'catch_up_days' => $this->catchUpDays];
            try {
                $result = match ($resource) {
                    'people' => ['count' => $people->run()],
                    'groups' => $directory->groups(),
                    'cards' => $directory->cards($this->cardActor($sync)),
                    'photos' => $directory->photos(),
                    'devices' => $directory->devices(),
                    'events' => $directory->events($sync, $this->catchUpFrom()),
                };
            } catch (ConnectionException|RuntimeException|ValidationException $exception) {
                $failed[] = $label;
                $error = $exception instanceof ConnectionException
                    && preg_match('/\bcURL error (?:(?:60|77|90):|42: operation aborted by pre-request callback)/', $exception->getMessage())
                    ? 'TlsCertificate'
                    : class_basename($exception);
                Audit::record('hikcentral.sync.failed', properties: $context + ['error_type' => $error]);

                continue;
            }
            Audit::record('hikcentral.sync.completed', properties: $context + $result);
        }
        if ($failed !== []) {
            throw new RuntimeException('Sincronización de HikCentral incompleta: '.implode(', ', $failed).'. Consulte la auditoría.');
        }
    }

    private function catchUpFrom(): ?CarbonImmutable
    {
        return $this->catchUpDays === null ? null
            : CarbonImmutable::now(Settings::timezone())->startOfDay()->subDays($this->catchUpDays)->utc();
    }

    private function cardActor(HikCentralSync $sync): User
    {
        $actor = User::find($sync->configured_by);
        if (! $actor || ! Gate::forUser($actor)->allows('settings.integration') || ! Gate::forUser($actor)->allows('integrations.configure')) {
            throw new RuntimeException('Un administrador autorizado debe volver a guardar la sincronización de tarjetas.');
        }

        return $actor;
    }
}
