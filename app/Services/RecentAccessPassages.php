<?php

namespace App\Services;

use App\Models\Movement;
use App\Support\CompanyAccess;
use App\Support\HikCentralEventTypes;
use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

class RecentAccessPassages
{
    public const PEOPLE_WINDOW_SECONDS = 10;

    public const VEHICLE_WINDOW_SECONDS = 180;

    /**
     * @param  Collection<int, Movement>  $readings
     * @return list<array{movement: Movement, label: string}>
     */
    public function forAreaReadings(Collection $readings, bool $showVehicles): array
    {
        $readings = $readings->filter(fn (Movement $movement) => $showVehicles
            ? $movement->vehicle_id !== null
            : $movement->person_id !== null && $movement->vehicle_id === null)->values();

        if ($showVehicles) {
            return array_map(fn (array $burst) => $this->passage($burst), $this->groupReadings($readings->all(), true));
        }

        return $this->peoplePassages([$readings->sortByDesc(fn (Movement $movement) => [$movement->occurred_at->getTimestamp(), $movement->id])->values()], null);
    }

    /**
     * @return list<array{movement: Movement, label: string}>
     */
    public function forPanel(bool $showVehicles): array
    {
        if (! $showVehicles) {
            return $this->peoplePassages();
        }

        $window = $this->windowSeconds($showVehicles);
        $readings = [];
        $passages = [];
        foreach ($this->readingBatches($showVehicles) as $batch) {
            array_push($readings, ...$batch->all());
            $passages = $this->groupReadings($readings, $showVehicles);
            if (count($passages) >= 20) {
                $latestPassages = array_slice($passages, -20);
                $oldestIncluded = $latestPassages[0]['start'];
                $oldestRead = min(array_map(fn (Movement $reading) => $reading->occurred_at->getTimestamp(), $readings));
                if ($oldestRead < $oldestIncluded - $window) {
                    $passages = $latestPassages;
                    break;
                }
            }
        }

        $passages = array_slice($passages, -20);
        usort($passages, fn (array $a, array $b) => [$b['start'], $b['first']->id] <=> [$a['start'], $a['first']->id]);

        $result = array_map(fn (array $burst) => $this->passage($burst), $passages);
        $companyIds = auth()->check() ? app(CompanyAccess::class)->companyIds(auth()->user()) : null;
        (new Collection(array_column($result, 'movement')))->loadMissing([
            'snapshots',
            'vehicle.assignments' => fn ($query) => $query->whereNull('revoked_at')->whereNotNull('person_id')
                ->whereHas('person', fn ($people) => $people->when($companyIds !== null, fn ($q) => $q->whereIn('people.company_id', $companyIds)))
                ->with('person')->orderBy('id'),
        ]);

        return $result;
    }

    /**
     * @return array<int, array{people: array{entry: int, exit: int}, vehicles: array{entry: int, exit: int}}>
     */
    public function countsForDay(CarbonImmutable $start, CarbonImmutable $end): array
    {
        $counts = [];
        foreach (['people' => false, 'vehicles' => true] as $type => $showVehicles) {
            $batches = $this->dayReadingBatches($showVehicles, $start, $end);
            if ($showVehicles) {
                $readings = [];
                foreach ($batches as $batch) {
                    array_push($readings, ...$batch->all());
                }
                $passages = array_map(fn (array $burst) => $this->passage($burst), $this->groupReadings($readings, true));
            } else {
                $passages = $this->peoplePassages($batches, null);
            }

            foreach ($passages as $passage) {
                $movement = $passage['movement'];
                if ($movement->occurred_at->lt($start) || $movement->occurred_at->gte($end)) {
                    continue;
                }
                $direction = match ($passage['label']) {
                    'Entró' => 'entry',
                    'Salió' => 'exit',
                    default => null,
                };
                if ($direction === null) {
                    continue;
                }
                $companyId = $movement->device->company_id ?? 0;
                $counts[$companyId] ??= [
                    'people' => ['entry' => 0, 'exit' => 0],
                    'vehicles' => ['entry' => 0, 'exit' => 0],
                ];
                $counts[$companyId][$type][$direction]++;
            }
        }

        return $counts;
    }

    /**
     * Return only the consecutive readings in the passage containing the selected dashboard row.
     *
     * @return Collection<int, Movement>
     */
    public function readingsForPassage(Movement $selected, bool $showVehicles): Collection
    {
        $window = $this->windowSeconds($showVehicles);
        $subject = $showVehicles ? 'vehicle_id' : 'person_id';
        $key = $this->tagAtAccessPoint($selected, $showVehicles);
        $readings = Movement::with(['device', 'reader', 'snapshots'])
            ->where('card_number', $selected->card_number)
            ->where('device_id', $selected->device_id)
            ->where($subject, $selected->{$subject})
            ->when(! $showVehicles, fn (Builder $query) => $query->whereNull('vehicle_id'))
            ->orderBy('occurred_at')->orderBy('id')
            ->when(auth()->check(), fn (Builder $query) => app(CompanyAccess::class)->constrainMovements($query, auth()->user()))
            ->get();
        $matching = $readings->filter(fn (Movement $reading) => $this->tagAtAccessPoint($reading, $showVehicles) === $key)->values();
        $passage = [];
        $anchor = null;
        $previousTime = null;
        foreach ($matching as $reading) {
            $time = $reading->occurred_at->getTimestamp();
            $baseline = $showVehicles ? $anchor : $previousTime;
            if ($baseline === null || $time - $baseline > $window) {
                if (collect($passage)->contains('id', $selected->id)) {
                    return new Collection($passage);
                }
                $passage = [];
                $anchor = $time;
            }
            $passage[] = $reading;
            $previousTime = $time;
        }

        return collect($passage)->contains('id', $selected->id) ? new Collection($passage) : new Collection([$selected]);
    }

    /**
     * @return Generator<int, Collection<int, Movement>>
     */
    private function readingBatches(bool $showVehicles, ?CarbonImmutable $end = null): Generator
    {
        $query = Movement::with($end === null ? ['vehicle', 'person', 'device', 'reader'] : ['device', 'reader'])
            ->whereNotNull($showVehicles ? 'vehicle_id' : 'person_id')
            ->when(! $showVehicles, fn (Builder $query) => $query->whereNull('vehicle_id'))
            ->when($end !== null, fn (Builder $query) => $query->where('occurred_at', '<', $end))
            ->latest('occurred_at')->latest('id')->limit(100);
        if (auth()->check()) {
            app(CompanyAccess::class)->constrainMovements($query, auth()->user());
        }
        $last = null;
        do {
            $batch = (clone $query)
                ->when($last, fn ($q, Movement $last) => $q->whereRowValues(['occurred_at', 'id'], '<', [$last->occurred_at, $last->id]))
                ->get(['id', 'occurred_at', 'device_id', 'device_reader_id', 'person_id', 'vehicle_id', 'card_number', 'event_type', 'direction', 'location']);
            if ($batch->isNotEmpty()) {
                yield $batch;
            }
            $last = $batch->last();
        } while ($batch->count() === 100);
    }

    /**
     * @return Generator<int, Collection<int, Movement>>
     */
    private function dayReadingBatches(bool $showVehicles, CarbonImmutable $start, CarbonImmutable $end): Generator
    {
        $lastTime = null;
        $window = $this->windowSeconds($showVehicles);
        foreach ($this->readingBatches($showVehicles, $end) as $batch) {
            $included = new Collection;
            foreach ($batch as $movement) {
                $time = $movement->occurred_at->getTimestamp();
                if ($lastTime === null && $time < $start->getTimestamp()) {
                    return;
                }
                if ($time < $start->getTimestamp() && $lastTime !== null && $lastTime - $time > $window) {
                    if ($included->isNotEmpty()) {
                        yield $included;
                    }

                    return;
                }
                $included->push($movement);
                $lastTime = $time;
            }
            if ($included->isNotEmpty()) {
                yield $included;
            }
        }
    }

    /**
     * People readings retain the existing consecutive-gap grouping behavior.
     *
     * @return list<array{movement: Movement, label: string}>
     */
    private function peoplePassages(?iterable $batches = null, ?int $limit = 20): array
    {
        $window = self::PEOPLE_WINDOW_SECONDS;
        $bursts = $active = [];
        foreach ($batches ?? $this->readingBatches(false) as $batch) {
            foreach ($batch as $movement) {
                $time = $movement->occurred_at->getTimestamp();
                $atLimit = $limit !== null && count($bursts) === $limit;
                if ($atLimit && $time < min(array_column($bursts, 'start')) - $window) {
                    break 2;
                }

                $key = $this->tagAtAccessPoint($movement, false);
                $index = $key !== null ? ($active[$key] ?? null) : null;
                if ($index === null || $bursts[$index]['start'] - $time > $window) {
                    if ($atLimit) {
                        continue;
                    }

                    $index = count($bursts);
                    $bursts[$index] = ['start' => $time, 'first' => $movement, 'valid' => null, 'ambiguous' => false];
                    if ($key !== null) {
                        $active[$key] = $index;
                    }
                }

                $burst = &$bursts[$index];
                $burst['start'] = $time;
                $burst['first'] = $movement;
                if ($key !== null && $this->hasValidDirection($movement)) {
                    $previous = $burst['valid'];
                    $burst['ambiguous'] = $previous?->occurred_at->equalTo($movement->occurred_at)
                        && ($burst['ambiguous'] || $previous->direction !== $movement->direction);
                    $burst['valid'] = $movement;
                }
                unset($burst);
            }
        }

        $passages = array_map(fn (array $burst) => $this->passage($burst), $bursts);
        usort($passages, fn (array $a, array $b) => [$b['movement']->occurred_at->getTimestamp(), $b['movement']->id] <=> [$a['movement']->occurred_at->getTimestamp(), $a['movement']->id]);

        return $passages;
    }

    /**
     * @param  list<Movement>  $readings
     * @return list<array{start: int, first: Movement, valid: ?Movement, ambiguous: bool, paired: bool}>
     */
    private function groupReadings(array $readings, bool $showVehicles): array
    {
        usort($readings, fn (Movement $a, Movement $b) => [$a->occurred_at->getTimestamp(), $a->id] <=> [$b->occurred_at->getTimestamp(), $b->id]);
        $window = $this->windowSeconds($showVehicles);
        $groups = $active = [];
        foreach ($readings as $movement) {
            $time = $movement->occurred_at->getTimestamp();
            $key = $this->tagAtAccessPoint($movement, $showVehicles);
            $index = $key !== null ? ($active[$key] ?? null) : null;
            if ($index === null || $time - $groups[$index]['start'] > $window) {
                $index = count($groups);
                $groups[$index] = ['start' => $time, 'first' => $movement, 'valid' => null, 'ambiguous' => false,
                    'paired' => $showVehicles && $movement->reader?->paired_reader_id !== null];
                if ($key !== null) {
                    $active[$key] = $index;
                }
            }

            if ($key !== null && $this->hasValidDirection($movement)) {
                $previous = $groups[$index]['valid'];
                if ($previous === null) {
                    $groups[$index]['valid'] = $movement;
                } elseif ($previous->occurred_at->equalTo($movement->occurred_at) && $previous->direction !== $movement->direction) {
                    $groups[$index]['ambiguous'] = true;
                }
            }
        }

        usort($groups, fn (array $a, array $b) => $a['start'] <=> $b['start']);

        return $groups;
    }

    private function tagAtAccessPoint(Movement $movement, bool $showVehicles): ?string
    {
        if ($movement->card_number === null || $movement->card_number === '') {
            return null;
        }

        $reader = $movement->reader;
        $access = $showVehicles && $reader?->paired_reader_id !== null
            ? ['pair', min((int) $reader->id, (int) $reader->paired_reader_id), max((int) $reader->id, (int) $reader->paired_reader_id)]
            : ['door', $reader?->door_index_code ?: ($reader?->door_name ?: $movement->location)];

        return json_encode([
            $movement->card_number,
            $movement->device_id,
            $access,
            $showVehicles ? $movement->vehicle_id : $movement->person_id,
        ], JSON_THROW_ON_ERROR);
    }

    private function hasValidDirection(Movement $movement): bool
    {
        return in_array($movement->direction, ['entry', 'exit'], true)
            && (HikCentralEventTypes::outcome($movement->event_type) === 'granted' || $movement->event_type === '5:1');
    }

    /**
     * @param  array{first: Movement, valid: ?Movement, ambiguous: bool}  $burst
     * @return array{movement: Movement, label: string}
     */
    private function passage(array $burst): array
    {
        if ($burst['paired'] ?? false) {
            $movement = $burst['first'];

            return ['movement' => $movement, 'label' => match (true) {
                HikCentralEventTypes::outcome($movement->event_type) === 'denied' => $movement->passage(),
                $burst['ambiguous'] && $burst['valid']?->occurred_at->equalTo($movement->occurred_at) => 'Sentido no determinado',
                $this->hasValidDirection($movement) => $movement->direction === 'entry' ? 'Entró' : 'Salió',
                default => 'Sentido no determinado',
            }];
        }
        $movement = $burst['valid'] ?? $burst['first'];

        return ['movement' => $movement, 'label' => match (true) {
            $burst['ambiguous'] => 'Sentido no determinado',
            $burst['valid'] !== null => $movement->direction === 'entry' ? 'Entró' : 'Salió',
            filled($movement->card_number) && HikCentralEventTypes::outcome($movement->event_type) !== 'denied' => 'Sentido no determinado',
            default => $movement->passage(),
        }];
    }

    private function windowSeconds(bool $showVehicles): int
    {
        return $showVehicles ? self::VEHICLE_WINDOW_SECONDS : self::PEOPLE_WINDOW_SECONDS;
    }
}
