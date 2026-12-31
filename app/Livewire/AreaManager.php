<?php

namespace App\Livewire;

use App\Models\Area;
use App\Models\AreaReaderAssignment;
use App\Models\Company;
use App\Models\Device;
use App\Models\DeviceReader;
use App\Models\Movement;
use App\Services\AreaOccupancy;
use App\Support\CompanyAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Component;

class AreaManager extends Component
{
    #[Locked]
    public ?int $editingId = null;

    public string $name = '';

    public string $companyId = '';

    public string $parentId = '';

    public function updatedCompanyId(): void
    {
        $this->parentId = '';
    }

    public function editArea(int $id): void
    {
        Gate::authorize('devices.edit');
        $area = app(CompanyAccess::class)->constrain(Area::query(), 'areas.company_id', auth()->user())->findOrFail($id);
        $this->resetErrorBag();
        $this->editingId = $area->id;
        $this->name = $area->name;
        $this->companyId = (string) $area->company_id;
        $this->parentId = (string) ($area->parent_id ?? '');
    }

    public function cancelEdit(): void
    {
        $this->reset(['editingId', 'name', 'companyId', 'parentId']);
        $this->resetErrorBag();
    }

    public function createArea(): void
    {
        Gate::authorize('devices.edit');
        $this->validateFields();
        $access = app(CompanyAccess::class);
        $created = DB::transaction(function () use ($access): bool {
            $company = $access->constrain(Company::query(), 'companies.id', auth()->user())->lockForUpdate()->find($this->companyId);
            if (! $company) {
                $this->addError('companyId', 'Seleccione una empresa a la que tenga acceso.');

                return false;
            }
            if ($this->parentId !== '' && ! Area::where('company_id', $company->id)->whereKey($this->parentId)->exists()) {
                $this->addError('parentId', 'Seleccione un área superior de la misma empresa.');

                return false;
            }
            Area::create(['name' => $this->name, 'company_id' => $company->id, 'parent_id' => $this->parentId !== '' ? (int) $this->parentId : null]);

            return true;
        });
        if (! $created) {
            return;
        }
        $this->reset(['name', 'parentId']);
        session()->flash('status', 'Área creada.');
    }

    public function updateArea(): void
    {
        Gate::authorize('devices.edit');
        abort_if($this->editingId === null, 404);
        $this->validateFields();
        $access = app(CompanyAccess::class);
        $user = auth()->user();
        $original = $access->constrain(Area::query(), 'areas.company_id', $user)->findOrFail($this->editingId);
        $updated = DB::transaction(function () use ($access, $user, $original): bool {
            $companies = $access->constrain(Company::query(), 'companies.id', $user)
                ->whereIn('id', [$original->company_id, (int) $this->companyId])
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            if (! $companies->has((int) $this->companyId)) {
                $this->addError('companyId', 'Seleccione una empresa a la que tenga acceso.');

                return false;
            }
            $area = $access->constrain(Area::query(), 'areas.company_id', $user)->lockForUpdate()->findOrFail($original->id);
            if ((int) $area->company_id !== (int) $original->company_id) {
                $this->addError('companyId', 'El área cambió de empresa. Cancele y vuelva a editarla.');

                return false;
            }
            $companyChanged = (int) $area->company_id !== (int) $this->companyId;
            if ($companyChanged && Area::where('parent_id', $area->id)->exists()) {
                $this->addError('companyId', 'No se puede cambiar la empresa de un área con subáreas.');

                return false;
            }
            if ($companyChanged && AreaReaderAssignment::where('area_id', $area->id)->whereNull('ended_at')->lockForUpdate()->get()->isNotEmpty()) {
                $this->addError('companyId', 'Desasigne los lectores del área antes de cambiar su empresa.');

                return false;
            }
            $parentId = $this->parentId !== '' ? (int) $this->parentId : null;
            $parents = Area::where('company_id', (int) $this->companyId)->get()->keyBy('id');
            if ($parentId !== null && ! $parents->has($parentId)) {
                $this->addError('parentId', 'Seleccione un área superior de la misma empresa.');

                return false;
            }
            $visited = [];
            for ($parent = $parentId !== null ? $parents->get($parentId) : null; $parent !== null; $parent = $parents->get($parent->parent_id)) {
                if ((int) $parent->id === (int) $area->id || isset($visited[$parent->id])) {
                    $this->addError('parentId', 'Un área no puede depender de sí misma ni de una de sus subáreas.');

                    return false;
                }
                $visited[$parent->id] = true;
            }
            $values = ['name' => $this->name, 'company_id' => (int) $this->companyId, 'parent_id' => $parentId];
            if ($companyChanged) {
                $values['occupancy_after_assignment_id'] = AreaReaderAssignment::where('area_id', $area->id)->max('id') ?? 0;
            }
            $area->update($values);

            return true;
        });
        if (! $updated) {
            return;
        }
        $this->cancelEdit();
        session()->flash('status', 'Área actualizada.');
    }

    private function validateFields(): void
    {
        $this->name = trim($this->name);
        $this->validate([
            'name' => 'required|string|max:255',
            'companyId' => 'required|integer',
            'parentId' => 'nullable|integer',
        ], attributes: ['name' => 'nombre', 'companyId' => 'empresa', 'parentId' => 'área superior']);
    }

    public function setReaderArea(int $readerId, string $areaId): void
    {
        Gate::authorize('devices.edit');
        $this->resetErrorBag('readerArea');
        if ($areaId !== '' && (! ctype_digit($areaId) || (int) $areaId < 1)) {
            $this->addError('readerArea', 'Seleccione un área válida.');

            return;
        }
        $saved = DB::transaction(function () use ($readerId, $areaId): bool {
            $reader = DeviceReader::whereHas('device', fn ($query) => app(CompanyAccess::class)
                ->constrain($query, 'devices.company_id', auth()->user()))->findOrFail($readerId);
            $device = app(CompanyAccess::class)->constrain(Device::lockForUpdate(), 'devices.company_id', auth()->user())->findOrFail($reader->device_id);
            $reader = DeviceReader::where('device_id', $device->id)->lockForUpdate()->findOrFail($readerId);
            if ($areaId !== '' && ! Area::where('company_id', $device->company_id)->whereKey($areaId)->lockForUpdate()->first()) {
                return false;
            }
            $current = AreaReaderAssignment::where('device_reader_id', $reader->id)->whereNull('ended_at')->lockForUpdate()->first();
            if (($current?->area_id === null && $areaId === '') || (string) $current?->area_id === $areaId) {
                return true;
            }
            $now = now();
            $current?->update(['ended_at' => $now]);
            if ($areaId !== '') {
                AreaReaderAssignment::create([
                    'area_id' => (int) $areaId, 'device_reader_id' => $reader->id,
                    'started_at' => $now, 'after_movement_id' => Movement::max('id') ?? 0,
                ]);
            }

            return true;
        });
        if (! $saved) {
            $this->addError('readerArea', 'El área debe pertenecer a la misma empresa que el dispositivo.');

            return;
        }
        session()->flash('status', 'Área del lector actualizada.');
    }

    public function render()
    {
        abort_unless(auth()->user()->canAny(['movements.view', 'devices.edit']), 403);
        $access = app(CompanyAccess::class);
        $user = auth()->user();
        $areas = $access->constrain(Area::with(['company', 'parent']), 'areas.company_id', $user)->orderBy('name')->orderBy('id')->get();
        $excluded = $this->editingId === null ? [] : [$this->editingId];
        do {
            $previousCount = count($excluded);
            foreach ($areas as $area) {
                if ($area->parent_id !== null && in_array((int) $area->parent_id, $excluded, true) && ! in_array((int) $area->id, $excluded, true)) {
                    $excluded[] = (int) $area->id;
                }
            }
        } while (count($excluded) !== $previousCount);
        $manage = Gate::allows('devices.edit');
        $readers = $manage ? DeviceReader::with('device.company')
            ->whereHas('device', fn ($query) => $access->constrain($query, 'devices.company_id', $user))
            ->orderBy('device_id')->orderBy('id')->get() : collect();

        return view('livewire.area-manager', [
            'areas' => $areas,
            'parentOptions' => $areas->where('company_id', (int) $this->companyId)->whereNotIn('id', $excluded),
            'counts' => Gate::allows('movements.view') ? app(AreaOccupancy::class)->counts($areas) : null,
            'companies' => $manage ? $access->constrain(Company::query(), 'companies.id', $user)->orderBy('name')->get() : collect(),
            'readers' => $readers,
            'readerAreas' => $manage ? AreaReaderAssignment::whereIn('device_reader_id', $readers->modelKeys())
                ->whereNull('ended_at')->get()->keyBy('device_reader_id') : collect(),
        ]);
    }
}
