<?php

namespace App\Services;

use App\Models\Movement;
use App\Support\HikCentralEventTypes;
use Generator;
use Illuminate\Database\Eloquent\Collection;

class RecentAccessPassages
{
    public const WINDOW_SECONDS = 10;

    /**
     * @return list<array{movement: Movement, label: string}>
     */
    public function forPanel(bool $showVehicles): array
    {
        $bursts = $active = [];
        foreach ($this->readings($showVehicles) as $movement) {
            $time = $movement->occurred_at->getTimestamp();
            $atLimit = count($bursts) === 20;
            // Once all 20 bursts are past the window, no older reading can change them.
            if ($atLimit && $time < min(array_column($bursts, 'start')) - self::WINDOW_SECONDS) {
                break;
            }

            $key = $this->tagAtAccessPoint($movement, $showVehicles);
            $index = $key !== null ? ($active[$key] ?? null) : null;
            if ($index === null || $bursts[$index]['start'] - $time > self::WINDOW_SECONDS) {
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
                // We scan newest to oldest. Opposing valid reads at the earliest time have no reliable order.
                $previous = $burst['valid'];
                $burst['ambiguous'] = $previous?->occurred_at->equalTo($movement->occurred_at)
                    && ($burst['ambiguous'] || $previous->direction !== $movement->direction);
                $burst['valid'] = $movement;
            }
            unset($burst);
        }

        $passages = array_map(function (array $burst): array {
            $movement = $burst['valid'] ?? $burst['first'];

            return ['movement' => $movement, 'label' => match (true) {
                $burst['ambiguous'] => 'Sentido no determinado',
                $burst['valid'] !== null => $movement->direction === 'entry' ? 'Entró' : 'Salió',
                filled($movement->card_number) && HikCentralEventTypes::outcome($movement->event_type) !== 'denied' => 'Sentido no determinado',
                default => $movement->passage(),
            }];
        }, $bursts);

        usort($passages, fn (array $a, array $b) => [$b['movement']->occurred_at, $b['movement']->id] <=> [$a['movement']->occurred_at, $a['movement']->id]);

        return $passages;
    }

    /**
     * Return only the consecutive readings in the passage containing the selected dashboard row.
     *
     * @return Collection<int, Movement>
     */
    public function readingsForPassage(Movement $selected, bool $showVehicles): Collection
    {
        $subject = $showVehicles ? 'vehicle_id' : 'person_id';
        $key = $this->tagAtAccessPoint($selected, $showVehicles);
        $readings = Movement::with(['device', 'reader'])
            ->where('card_number', $selected->card_number)
            ->where('device_id', $selected->device_id)
            ->where($subject, $selected->{$subject})
            ->orderBy('occurred_at')->orderBy('id')
            ->get();
        $matching = $readings->filter(fn (Movement $reading) => $this->tagAtAccessPoint($reading, $showVehicles) === $key)->values();
        $index = $matching->search(fn (Movement $reading) => $reading->id === $selected->id);

        if ($index === false) {
            return new Collection([$selected]);
        }

        $from = $to = $index;
        while ($from > 0 && $matching[$from]->occurred_at->getTimestamp() - $matching[$from - 1]->occurred_at->getTimestamp() <= self::WINDOW_SECONDS) {
            $from--;
        }
        while ($to < $matching->count() - 1 && $matching[$to + 1]->occurred_at->getTimestamp() - $matching[$to]->occurred_at->getTimestamp() <= self::WINDOW_SECONDS) {
            $to++;
        }

        return $matching->slice($from, $to - $from + 1)->values();
    }

    /**
     * @return Generator<int, Movement>
     */
    private function readings(bool $showVehicles): Generator
    {
        $query = Movement::with(['vehicle', 'person', 'device', 'reader'])
            ->whereNotNull($showVehicles ? 'vehicle_id' : 'person_id')
            ->latest('occurred_at')->latest('id')->limit(100);
        $last = null;
        do {
            $batch = (clone $query)
                ->when($last, fn ($q, Movement $last) => $q->whereRowValues(['occurred_at', 'id'], '<', [$last->occurred_at, $last->id]))
                ->get(['id', 'occurred_at', 'device_id', 'device_reader_id', 'person_id', 'vehicle_id', 'card_number', 'event_type', 'direction', 'location']);

            foreach ($batch as $movement) {
                yield $movement;
            }
            $last = $batch->last();
        } while ($batch->count() === 100);
    }

    private function tagAtAccessPoint(Movement $movement, bool $showVehicles): ?string
    {
        if ($movement->card_number === null || $movement->card_number === '') {
            return null;
        }

        return json_encode([
            $movement->card_number,
            $movement->device_id,
            $movement->reader?->door_index_code ?: ($movement->reader?->door_name ?: $movement->location),
            $showVehicles ? $movement->vehicle_id : $movement->person_id,
        ], JSON_THROW_ON_ERROR);
    }

    private function hasValidDirection(Movement $movement): bool
    {
        return in_array($movement->direction, ['entry', 'exit'], true)
            && (HikCentralEventTypes::outcome($movement->event_type) === 'granted' || $movement->event_type === '5:1');
    }
}
