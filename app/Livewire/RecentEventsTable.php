<?php

namespace App\Livewire;

use App\Models\Movement;
use App\Services\RecentAccessPassages;
use App\Support\CompanyAccess;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithoutUrlPagination;
use Livewire\WithPagination;

class RecentEventsTable extends Component
{
    use WithoutUrlPagination, WithPagination;

    #[Locked]
    public bool $showVehicles;

    #[Locked]
    public ?int $historyMovementId = null;

    public function mount(bool $showVehicles): void
    {
        $this->showVehicles = $showVehicles;
    }

    public function showReadings(int $movementId): void
    {
        Gate::authorize('movements.view');

        $this->historyMovementId = app(CompanyAccess::class)->constrainMovements(Movement::query(), auth()->user())
            ->whereNotNull($this->showVehicles ? 'vehicle_id' : 'person_id')
            ->when(! $this->showVehicles, fn ($query) => $query->whereNull('vehicle_id'))
            ->whereNotNull('card_number')->where('card_number', '<>', '')
            ->findOrFail($movementId)->id;
        $this->resetPage('readingsPage');
    }

    public function closeReadings(): void
    {
        $this->historyMovementId = null;
    }

    public function render(): View
    {
        Gate::authorize('movements.view');

        return view('livewire.recent-events-table', [
            'recentPassages' => app(RecentAccessPassages::class)->forPanel($this->showVehicles),
            'historyMovement' => $this->historyMovementId === null ? null : app(CompanyAccess::class)
                ->constrainMovements(Movement::with('reader'), auth()->user())->findOrFail($this->historyMovementId),
            'readings' => $this->historyMovementId === null ? null : app(RecentAccessPassages::class)
                ->readingsForPassage(app(CompanyAccess::class)
                    ->constrainMovements(Movement::with('reader'), auth()->user())->findOrFail($this->historyMovementId), $this->showVehicles),
        ]);
    }
}
