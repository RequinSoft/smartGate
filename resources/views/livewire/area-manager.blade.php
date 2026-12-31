<div>
    @if(session('status'))<div role="status" class="alert success">{{ session('status') }}</div>@endif
    @if($errors->any())<div role="alert" class="alert error"><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
    <p class="muted">La ocupación es estimada a partir de lecturas autorizadas posteriores a la configuración de cada lector. No garantiza presencia física: puede haber lecturas perdidas o personas y vehículos con ubicación desconocida. Los totales de un área incluyen sus subáreas; los ocupantes de vehículos no se infieren.</p>
    @if(($editingId && auth()->user()->can('areas.edit')) || (!$editingId && auth()->user()->can('areas.create')))
        <section class="card">
            <h2>{{ $editingId ? 'Editar área' : 'Crear área o subárea' }}</h2>
            <form wire:submit="{{ $editingId ? 'updateArea' : 'createArea' }}">
                <div class="form-grid">
                    <x-input label="Nombre" wire:model="name" required maxlength="255" />
                    <x-select label="Empresa" wire:model.live="companyId" required>
                        <option value="">Seleccionar…</option>
                        @foreach($companies as $company)<option value="{{ $company->id }}">{{ $company->name }}</option>@endforeach
                    </x-select>
                    <x-select label="Área superior (opcional)" wire:model="parentId">
                        <option value="">Área principal</option>
                        @foreach($parentOptions as $area)<option value="{{ $area->id }}">{{ $area->name }}{{ $area->parent ? ' · '.$area->parent->name : '' }}</option>@endforeach
                    </x-select>
                </div>
                <p class="muted small">Cambiar el área superior recalcula la ocupación. Para cambiar la empresa, el área no debe tener subáreas ni lectores asignados; su ocupación se reinicia, pero se conserva el historial anterior.</p>
                <div class="actions">
                    <button type="submit" wire:loading.attr="disabled">{{ $editingId ? 'Guardar cambios' : 'Crear área' }}</button>
                    @if($editingId)<button type="button" class="secondary" wire:click="cancelEdit">Cancelar</button>@endif
                </div>
            </form>
        </section>
    @endif
    <section class="card">
        <h2>Áreas</h2>
        <div class="table-wrap"><table>
            <thead><tr><th>Área</th><th>Área superior</th><th>Empresa</th>@if($counts !== null)<th>Personas estimadas</th><th>Vehículos estimados</th>@endif @can('areas.edit')<th>Acciones</th>@endcan</tr></thead>
            <tbody>
                @forelse($areas as $area)
                    <tr wire:key="area-{{ $area->id }}"><td>{{ $area->name }}</td><td>{{ $area->parent?->name ?? '—' }}</td><td>{{ $area->company->name }}</td>@if($counts !== null)<td>{{ $counts[$area->id]['people'] }}</td><td>{{ $counts[$area->id]['vehicles'] }}</td>@endif @can('areas.edit')<td><button type="button" class="secondary" wire:click="editArea({{ $area->id }})">Editar</button></td>@endcan</tr>
                @empty<tr><td colspan="{{ ($counts !== null ? 5 : 3) + (auth()->user()->can('areas.edit') ? 1 : 0) }}" class="empty">No hay áreas registradas.</td></tr>@endforelse
            </tbody>
        </table></div>
    </section>
    @can('areas.assign')
        <section class="card">
            <h2>Áreas de los lectores</h2>
            <p class="muted">Asigne un área de la misma empresa a cada lector de entrada y salida. Una entrada sitúa al identificador en esa área; una salida lo sitúa en el área superior o en el exterior si no tiene área superior. Configure el sentido y las parejas de lectores en Dispositivos; los dos lectores de una pareja deben tener la misma área para interpretar correctamente el paso. Los eventos anteriores a la asignación no se cuentan.</p>
            <div class="table-wrap"><table>
                <thead><tr><th>Dispositivo</th><th>Lector</th><th>Empresa</th><th>Área</th></tr></thead>
                <tbody>
                    @forelse($readers as $reader)
                        <tr wire:key="area-reader-{{ $reader->id }}">
                            <td>{{ $reader->device->name }}</td><td>{{ $reader->label() }} · {{ $reader->door_name ?? 'Sin puerta' }}</td><td>{{ $reader->device->company?->name ?? 'Sin empresa' }}</td>
                            <td><select wire:key="reader-area-select-{{ $reader->id }}-{{ $readerAreas[$reader->id]->id ?? 'unassigned' }}" aria-label="Área de {{ $reader->label() }}" wire:change="setReaderArea({{ $reader->id }}, $event.target.value)" wire:loading.attr="disabled" wire:target="setReaderArea">
                                <option value="" @selected(!isset($readerAreas[$reader->id]))>Sin área</option>
                                @foreach($areas->where('company_id', $reader->device->company_id) as $area)
                                    <option value="{{ $area->id }}" @selected(($readerAreas[$reader->id]->area_id ?? null) === $area->id)>{{ $area->name }}{{ $area->parent ? ' · '.$area->parent->name : '' }}</option>
                                @endforeach
                            </select>
                            @if($reader->paired_reader_id && ($readerAreas[$reader->id]->area_id ?? null) !== ($readerAreas[$reader->paired_reader_id]->area_id ?? null))
                                <small class="muted">La pareja tiene otra área o no está configurada.</small>
                            @endif
                            </td>
                        </tr>
                    @empty<tr><td colspan="4" class="empty">Aún no se han detectado lectores.</td></tr>@endforelse
                </tbody>
            </table></div>
        </section>
    @endcan
</div>
