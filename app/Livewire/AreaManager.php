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
use Livewire\Component;

class AreaManager extends Component
{
    public string $name = '';

    public string $companyId = '';

    public string $parentId = '';

    public function createArea(): void
    {
        Gate::authorize('devices.edit');
        $this->name = trim($this->name);
        $this->validate([
            'name' => 'required|string|max:255',
            'companyId' => 'required|integer',
            'parentId' => 'nullable|integer',
        ], attributes: ['name' => 'nombre', 'companyId' => 'empresa', 'parentId' => 'área superior']);
        $access = app(CompanyAccess::class);
        $company = $access->constrain(Company::query(), 'companies.id', auth()->user())->find($this->companyId);
        if (! $company) {
            $this->addError('companyId', 'Seleccione una empresa a la que tenga acceso.');

            return;
        }
        if ($this->parentId !== '' && ! Area::where('company_id', $company->id)->whereKey($this->parentId)->exists()) {
            $this->addError('parentId', 'Seleccione un área superior de la misma empresa.');

            return;
        }
        Area::create(['name' => trim($this->name), 'company_id' => $company->id, 'parent_id' => $this->parentId !== '' ? (int) $this->parentId : null]);
        $this->reset(['name', 'parentId']);
        session()->flash('status', 'Área creada.');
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
            if ($areaId !== '' && ! Area::where('company_id', $device->company_id)->whereKey($areaId)->exists()) {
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
        $manage = Gate::allows('devices.edit');
        $readers = $manage ? DeviceReader::with('device.company')
            ->whereHas('device', fn ($query) => $access->constrain($query, 'devices.company_id', $user))
            ->orderBy('device_id')->orderBy('id')->get() : collect();

        return view('livewire.area-manager', [
            'areas' => $areas,
            'counts' => Gate::allows('movements.view') ? app(AreaOccupancy::class)->counts($areas) : null,
            'companies' => $manage ? $access->constrain(Company::query(), 'companies.id', $user)->orderBy('name')->get() : collect(),
            'readers' => $readers,
            'readerAreas' => $manage ? AreaReaderAssignment::whereIn('device_reader_id', $readers->modelKeys())
                ->whereNull('ended_at')->get()->keyBy('device_reader_id') : collect(),
        ]);
    }
}
