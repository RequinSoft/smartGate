<?php

namespace App\Services;

use App\Models\Area;
use App\Models\AreaReaderAssignment;
use App\Models\Movement;
use App\Support\HikCentralEventTypes;
use Illuminate\Database\Eloquent\Collection;

class AreaOccupancy
{
    /**
     * @param  Collection<int, Area>  $areas
     * @return array<int, array{people: int, vehicles: int}>
     */
    public function counts(Collection $areas, bool $includeVehicles = true): array
    {
        $areas = $areas->keyBy('id');
        $counts = $areas->map(fn () => ['people' => 0, 'vehicles' => 0])->all();
        $assignments = AreaReaderAssignment::whereIn('area_id', $areas->keys())->orderBy('started_at')->orderBy('id')->get()
            ->filter(fn (AreaReaderAssignment $assignment) => (int) $assignment->company_id === (int) $areas[$assignment->area_id]->company_id
                && $assignment->id > $areas[$assignment->area_id]->occupancy_after_assignment_id);
        if ($assignments->isEmpty()) {
            return $counts;
        }

        $byReader = $assignments->groupBy('device_reader_id');
        foreach ($includeVehicles ? ['people' => false, 'vehicles' => true] : ['people' => false] as $type => $vehicles) {
            $subjectColumn = $vehicles ? 'vehicle_id' : 'person_id';
            $query = Movement::whereIn('device_reader_id', $byReader->keys())
                ->where('occurred_at', '>=', $assignments->min('started_at'))
                ->where('occurred_at', '<=', now())
                ->whereNotNull($subjectColumn)
                ->when(! $vehicles, fn ($q) => $q->whereNull('vehicle_id'));
            $lastId = 0;
            do {
                $ids = (clone $query)->where($subjectColumn, '>', $lastId)
                    ->select($subjectColumn)->distinct()->orderBy($subjectColumn)->limit(100)->pluck($subjectColumn);
                if ($ids->isEmpty()) {
                    break;
                }
                $lastId = $ids->last();
                $movementAreas = [];
                $readings = (clone $query)->with('reader')->whereIn($subjectColumn, $ids)
                    ->orderByDesc('occurred_at')->orderByDesc('id')->get()
                    ->filter(function (Movement $movement) use ($byReader, &$movementAreas): bool {
                        $assignment = $byReader[$movement->device_reader_id]->first(
                            fn (AreaReaderAssignment $item) => $movement->id > $item->after_movement_id
                                && $movement->occurred_at->gte($item->started_at)
                                && ($item->ended_at === null || $movement->occurred_at->lt($item->ended_at))
                        );
                        if ($assignment === null) {
                            return false;
                        }
                        $movementAreas[$movement->id] = $assignment->area_id;

                        return true;
                    })->values();
                $passages = app(RecentAccessPassages::class)->forAreaReadings($readings, $vehicles);
                usort($passages, fn ($a, $b) => [$b['movement']->occurred_at->getTimestamp(), $b['movement']->id]
                    <=> [$a['movement']->occurred_at->getTimestamp(), $a['movement']->id]);
                $seen = [];
                foreach ($passages as $passage) {
                    $movement = $passage['movement'];
                    $label = $passage['label'];
                    if ($label === 'Entrada' && $movement->event_type === '5:1') {
                        $label = 'Entró';
                    } elseif ($label === 'Salida' && $movement->event_type === '5:1') {
                        $label = 'Salió';
                    }
                    if (! in_array($label, ['Entró', 'Salió'], true)
                        || (HikCentralEventTypes::outcome($movement->event_type) !== 'granted' && $movement->event_type !== '5:1')) {
                        continue;
                    }
                    $area = $areas[$movementAreas[$movement->id]];
                    $subject = $vehicles ? $movement->vehicle_id : $movement->person_id;
                    $key = $area->company_id.':'.$subject;
                    if (isset($seen[$key])) {
                        continue;
                    }
                    $seen[$key] = true;
                    $area = $label === 'Salió' ? $areas->get($area->parent_id) : $area;
                    while ($area !== null) {
                        $counts[$area->id][$type]++;
                        $area = $areas->get($area->parent_id);
                    }
                }
            } while ($ids->count() === 100);
        }

        return $counts;
    }
}
