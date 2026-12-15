<?php

namespace App\Jobs;

use App\Models\HikCentralSync;
use App\Models\User;
use App\Services\ImportPeople;
use App\Services\SyncHikCentralDirectory;
use App\Support\Audit;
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

    public int $timeout = 1800;

    public int $uniqueFor = 3600;

    public function __construct(public bool $manual = false) {}

    public function middleware(): array
    {
        return [(new WithoutOverlapping('hikcentral-import'))->shared()->dontRelease()->expireAfter(1860)];
    }

    public static function dispatchDue(): void
    {
        if (HikCentralSync::enabled()->where('interval_minutes', '>', 0)->get()->contains(fn (HikCentralSync $sync) => $sync->isDue())) {
            self::dispatch();
        }
    }

    public function handle(ImportPeople $people, SyncHikCentralDirectory $directory): void
    {
        $failed = [];
        foreach (HikCentralSync::RESOURCES as $resource => $label) {
            $sync = HikCentralSync::query()->findOrFail($resource);
            if (! $sync->enabled || (! $this->manual && ! $sync->isDue())) {
                continue;
            }
            $sync->update(['last_started_at' => now()]);
            $context = ['resource' => $resource, 'manual' => $this->manual];
            try {
                $result = match ($resource) {
                    'people' => ['count' => $people->run()],
                    'groups' => $directory->groups(),
                    'cards' => $directory->cards($this->cardActor($sync)),
                    'photos' => $directory->photos(),
                    'devices' => $directory->devices(),
                    'events' => $directory->events($sync),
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

    private function cardActor(HikCentralSync $sync): User
    {
        $actor = User::find($sync->configured_by);
        if (! $actor || ! Gate::forUser($actor)->allows('settings.manage') || ! Gate::forUser($actor)->allows('integrations.manage')) {
            throw new RuntimeException('Un administrador autorizado debe volver a guardar la sincronización de tarjetas.');
        }

        return $actor;
    }
}
