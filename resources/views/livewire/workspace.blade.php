<div>
    <div class="page-heading">
        <div><div class="eyebrow">SMARTGATE / {{ $isAudit ? 'AUDITORÍAS' : (str_starts_with($section, 'logs-') ? 'LOGS' : 'GESTIÓN') }}</div><h1>{{ \App\Livewire\Workspace::SECTIONS[$section][0] }}</h1></div>
        <span class="badge">{{ \App\Support\Settings::timezone() }} · {{ \App\Support\Settings::local(now(), 'Y-m-d') }}</span>
    </div>
    @if(session('status'))<div role="status" class="alert success">{{ session('status') }}</div>@endif
    @if($errors->any())
        <div role="alert" class="alert error"><strong>No se pudo completar la operación.</strong>
            <ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
        </div>
    @endif
    <div wire:loading class="alert">Procesando solicitud…</div>

    @if($section === 'areas')
        <livewire:area-manager />
    @elseif($section === 'areas-dashboard')
        <div wire:poll.60s>
            <p class="muted">Ocupación estimada a partir de las lecturas en los lectores asignados a cada área; no garantiza presencia física. Los totales incluyen las subáreas y los ocupantes de vehículos no se cuentan como personas. Se actualiza cada 60 segundos.</p>
            <div class="stats summary-stats">
                <section class="card"><span>Personas dentro (estimadas)</span><strong>{{ $areaDashboard['people'] }}</strong></section>
                <section class="card"><span>Vehículos dentro (estimados)</span><strong>{{ $areaDashboard['vehicles'] }}</strong></section>
            </div>
            @forelse($areaDashboard['companies'] as $company)
                <div wire:key="area-dashboard-company-{{ $company['id'] }}">
                    <h2>{{ $company['name'] }} <span class="muted small">{{ $company['people'] }} personas · {{ $company['vehicles'] }} vehículos</span></h2>
                    <div class="area-grid">
                        @foreach($company['areas'] as $area)
                            <section class="card" wire:key="area-dashboard-{{ $area['id'] }}">
                                <h3>{{ $area['name'] }}</h3>
                                <div class="area-figures">
                                    <div><strong>{{ $area['people'] }}</strong><span class="muted small">Personas</span></div>
                                    <div><strong>{{ $area['vehicles'] }}</strong><span class="muted small">Vehículos</span></div>
                                </div>
                                @unless($area['configured'])<p class="muted small">Sin lectores configurados</p>@endunless
                                @if($area['subareas'])
                                    <table><thead><tr><th>Subárea</th><th>Personas</th><th>Vehículos</th></tr></thead><tbody>
                                        @foreach($area['subareas'] as $subarea)
                                            <tr wire:key="area-dashboard-{{ $subarea['id'] }}"><td style="padding-left: {{ $subarea['depth'] * 12 }}px">{{ $subarea['name'] }}@unless($subarea['configured'])<small class="muted"> · sin lectores</small>@endunless</td><td>{{ $subarea['people'] }}</td><td>{{ $subarea['vehicles'] }}</td></tr>
                                        @endforeach
                                    </tbody></table>
                                @endif
                            </section>
                        @endforeach
                    </div>
                </div>
            @empty
                <section class="card"><p class="empty">No hay áreas registradas. Créelas en Administrativos › Áreas.</p></section>
            @endforelse
        </div>
    @elseif($section === 'inactive-summary')
        <div class="stats">
            @isset($inactiveSummary['rfid'])
                <section class="card"><span>RFID inactivos</span><strong>{{ $inactiveSummary['rfid']['total'] }}</strong>
                    <small class="muted">de {{ $inactiveSummary['rfid']['of'] }} registrados · {{ $inactiveSummary['rfid']['removed'] }} eliminados de HikCentral · {{ $inactiveSummary['rfid']['revoked'] }} revocados · {{ $inactiveSummary['rfid']['unassigned'] }} nunca asignados</small>
                    <div class="actions"><a class="button secondary" href="{{ route('inactive-rfid') }}">Ver RFID inactivos</a></div></section>
            @endisset
            @isset($inactiveSummary['groups'])
                <section class="card"><span>Grupos inactivos</span><strong>{{ $inactiveSummary['groups']['total'] }}</strong>
                    <small class="muted">de {{ $inactiveSummary['groups']['of'] }} registrados · eliminados de HikCentral</small>
                    <div class="actions"><a class="button secondary" href="{{ route('inactive-groups') }}">Ver grupos inactivos</a></div></section>
            @endisset
            @isset($inactiveSummary['people'])
                <section class="card"><span>Personas inactivas</span><strong>{{ $inactiveSummary['people']['total'] }}</strong>
                    <small class="muted">de {{ $inactiveSummary['people']['of'] }} registradas</small>
                    <div class="actions"><a class="button secondary" href="{{ route('inactive-people') }}">Ver personal inactivo</a></div></section>
            @endisset
            @isset($inactiveSummary['vehicles'])
                <section class="card"><span>Vehículos inactivos</span><strong>{{ $inactiveSummary['vehicles']['total'] }}</strong>
                    <small class="muted">de {{ $inactiveSummary['vehicles']['of'] }} registrados</small>
                    <div class="actions"><a class="button secondary" href="{{ route('inactive-vehicles') }}">Ver vehículos inactivos</a></div></section>
            @endisset
        </div>
        <p class="muted small">Un RFID está inactivo cuando no tiene una asignación vigente: fue eliminado de HikCentral, revocado o nunca se asignó. Los grupos y RFID eliminados de HikCentral se pasan a inactivos en la sincronización.</p>
    @elseif(in_array($section, ['people', 'inactive-people']))
        <section class="card">
            <div class="toolbar">
                <x-input label="Buscar por nombre o número" wire:model.live.debounce.400ms="search" />
                @if($section === 'people' && auth()->user()->can('people.create'))<button type="button" wire:click="createPerson">+ Añadir persona</button>@endif
            </div>
            <div class="table-wrap"><table><thead><tr><th>Foto</th><th>Empleado</th><th>Nombre</th><th>Empresa</th><th>Grupo</th><th>Departamento</th><th>HikCentral ID</th><th>Estado</th><th></th></tr></thead><tbody>
                @forelse($rows as $row)
                    <tr wire:key="person-{{ $row->id }}"><td>@if($row->hikcentral_photo_path)<a href="{{ route('people.photo', $row) }}" target="_blank" rel="noopener" title="Ampliar foto"><img class="person-photo" src="{{ route('people.photo', $row) }}" alt="Foto de {{ $row->name }}" loading="lazy" decoding="async"></a>@else<span class="person-photo person-photo-empty" aria-label="Sin foto">{{ mb_strtoupper(mb_substr($row->name, 0, 1)) }}</span>@endif</td><td>{{ $row->employee_number }}</td><td>{{ $row->name }}</td><td>{{ $row->company?->short_name ?? '—' }}</td><td>{{ $row->group?->name ?? '—' }}</td><td>{{ $row->department }}</td><td>{{ $row->hikcentral_id ?? 'Local' }}</td><td><span class="badge">{{ $row->active ? 'Activo' : 'Inactivo' }}</span></td><td><div class="actions">@can('people.edit')<button class="secondary" wire:click="editPerson({{ $row->id }})">Editar</button>@endcan @if($row->active && auth()->user()->can('people.deactivate'))<button class="secondary" wire:click="setPersonActive({{ $row->id }}, false)">Desactivar</button>@elseif(!$row->active && auth()->user()->can('people.reactivate'))<button class="secondary" wire:click="setPersonActive({{ $row->id }}, true)">Reactivar</button>@endif</div></td></tr>
                @empty<tr><td colspan="9" class="empty">{{ $section === 'people' ? 'No hay personal activo.' : 'No hay personal inactivo.' }}</td></tr>@endforelse
            </tbody></table></div>{{ $rows->links() }}
        </section>
        @if($showPersonModal)
            <div class="modal-backdrop" wire:click.self="closePersonModal" wire:keydown.escape.window="closePersonModal">
                <div class="modal" role="dialog" aria-modal="true" aria-labelledby="person-modal-title">
                    <div class="modal-header">
                        <h2 id="person-modal-title">{{ $editingId ? 'Editar persona' : 'Añadir persona' }}</h2>
                        <button type="button" class="modal-close" wire:click="closePersonModal" aria-label="Cerrar">&times;</button>
                    </div>
                    <form wire:submit="savePerson">
                        @if($errors->any())<div role="alert" class="alert error"><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
                        <div class="form-grid">
                            <x-input label="Nombre completo" wire:model="name" required maxlength="255" autofocus />
                            <x-input label="Número de empleado" wire:model="number" required maxlength="32" />
                            <x-input label="Departamento / organización" wire:model="department" maxlength="255" />
                            @if($companies->isNotEmpty())
                                <x-select label="Empresa" wire:model="personCompanyId" :required="!auth()->user()->hasRole('Administrador')" :disabled="$personCompanyManaged">
                                    <option value="">{{ auth()->user()->hasRole('Administrador') ? 'Sin empresa' : 'Seleccionar…' }}</option>
                                    @foreach($companies as $company)<option value="{{ $company->id }}">{{ $company->name }} ({{ $company->short_name }})</option>@endforeach
                                </x-select>
                            @endif
                        </div>
                        @if($personCompanyManaged)<p class="muted small">La empresa se determina por el grupo de HikCentral.</p>@endif
                        <div class="actions"><button wire:loading.attr="disabled">Guardar</button><button type="button" class="secondary" wire:click="closePersonModal">Cancelar</button></div>
                    </form>
                </div>
            </div>
        @endif
    @elseif(in_array($section, ['vehicles', 'personal-vehicles', 'company-vehicles', 'inactive-vehicles']))
        <section class="card">
            <div class="toolbar">
                <x-input label="Buscar placa" wire:model.live.debounce.400ms="search" />
                @if($section !== 'inactive-vehicles' && auth()->user()->can('vehicles.create'))<button type="button" wire:click="createVehicle">+ Añadir vehículo</button>@endif
            </div>
            @error('vehicle')<div role="alert" class="alert error">{{ $message }}</div>@enderror
            <div class="table-wrap"><table><thead><tr><th>Foto</th><th>Placa</th><th>{{ $section === 'personal-vehicles' ? 'Personal asignado' : 'Número económico' }}</th><th>Año</th><th>Tipo</th><th>Marca</th><th>Modelo</th><th>Versión</th><th>Color</th><th>RFID asignado</th><th></th></tr></thead><tbody>
                @forelse($rows as $row)<tr wire:key="vehicle-{{ $row->id }}"><td><img class="vehicle-photo" src="{{ $row->photo_path ? route('vehicles.photo', $row) : asset('images/default-vehicle.svg') }}" alt="Fotografía de {{ $row->plate }}"></td><td>{{ $row->plate }}</td>@if($section === 'personal-vehicles') @php($responsibles = $row->assignments->pluck('person.name')->filter(fn ($name) => $name !== null)->uniqueStrict())<td>{{ $responsibles->isEmpty() ? '—' : $responsibles->implode(', ') }}</td>@else<td>{{ $row->economic_number ?? '—' }}</td>@endif<td>{{ $row->year ?? '—' }}</td>@if(isset(\App\Models\Vehicle::OWNERSHIP_TYPES[$row->ownership]))<td>{{ \App\Models\Vehicle::OWNERSHIP_TYPES[$row->ownership] }}</td>@else<td><span class="badge badge-denied" title="Falta definir si el vehículo es personal o de la empresa"><span aria-hidden="true">⚠</span> Sin clasificar: definir personal/empresa</span></td>@endif<td>{{ $row->brand ?? '—' }}</td><td>{{ $row->model ?? '—' }}</td><td>{{ $row->version ?? '—' }}</td><td>{{ $row->color ?? '—' }}</td><td>{{ $row->assignments->pluck('tag.number')->push($row->hikcentralRfidTag?->number)->filter(fn ($number) => $number !== null)->uniqueStrict()->implode(', ') }}</td><td><div class="actions">@can('vehicles.edit')<button class="secondary" wire:click="editVehicle({{ $row->id }})">Editar</button>@endcan @if($row->active && auth()->user()->can('vehicles.deactivate'))<button class="secondary" wire:click="setVehicleActive({{ $row->id }}, false)">Desactivar</button>@elseif(!$row->active && auth()->user()->can('vehicles.reactivate'))<button class="secondary" wire:click="setVehicleActive({{ $row->id }}, true)">Reactivar</button>@endif @can('vehicles.delete')<button type="button" class="danger" wire:click="deleteVehicle({{ $row->id }})" data-confirm="¿Eliminar este vehículo de SmartGate? Se revocarán sus tarjetas, incluso las compartidas con personas, y se solicitará su baja en los equipos donde SmartGate las haya enviado. HikCentral no se modificará: allí las tarjetas pueden seguir activas." wire:loading.attr="disabled" wire:target="deleteVehicle">Eliminar</button>@endcan</div></td></tr>
                @empty<tr><td colspan="11" class="empty">{{ $section === 'inactive-vehicles' ? 'No hay vehículos inactivos.' : 'No hay vehículos activos.' }}</td></tr>@endforelse
            </tbody></table></div>{{ $rows->links() }}
        </section>
        @if($showVehicleModal)
            <div class="modal-backdrop" wire:click.self="closeVehicleModal" wire:keydown.escape.window="closeVehicleModal">
                <div class="modal" role="dialog" aria-modal="true" aria-labelledby="vehicle-modal-title">
                    <div class="modal-header">
                        <h2 id="vehicle-modal-title">{{ $editingId ? 'Editar vehículo' : 'Añadir vehículo' }}</h2>
                        <button type="button" class="modal-close" wire:click="closeVehicleModal" aria-label="Cerrar">&times;</button>
                    </div>
                    <form wire:submit="saveVehicle">
                        @if($errors->any())<div role="alert" class="alert error"><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
                        <div class="form-grid">
                            <x-input label="Placa / matrícula" wire:model="plate" required maxlength="32" />
                            <x-input label="Número económico (opcional)" wire:model="vehicleEconomicNumber" maxlength="100" />
                            <x-input label="Año (opcional)" type="number" wire:model="vehicleYear" min="1000" max="9999" />
                            @if(!$editingId)
                                <x-select label="RFID que se enviará a HikCentral" wire:model="vehicleRfidId" required>
                                    <option value="">Seleccionar…</option>
                                    @foreach($vehicleRfidTags as $tag)<option value="{{ $tag->id }}">{{ $tag->number }}{{ filled($tag->hikcentral_name) ? ' · '.$tag->hikcentral_name : '' }}</option>@endforeach
                                </x-select>
                            @elseif($currentVehicleRfidNumber !== '')
                                <p>RFID enviado a HikCentral: <strong>{{ $currentVehicleRfidNumber }}</strong></p>
                            @endif
                            <x-select label="Tipo de vehículo" wire:model.live="vehicleOwnership" required>
                                <option value="">Seleccionar…</option>
                                @foreach(\App\Models\Vehicle::OWNERSHIP_TYPES as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach
                            </x-select>
                            <x-input label="Marca" wire:model="vehicleBrand" required maxlength="100" />
                            <x-input label="Modelo" wire:model="vehicleModel" required maxlength="100" />
                            <x-input label="Versión" wire:model="vehicleVersion" required maxlength="100" />
                            <x-input label="Color" wire:model="vehicleColor" required maxlength="64" />
                            @if($vehicleOwnership === 'company')
                                <x-select label="Empresa propietaria" wire:model.live="vehicleCompanyId" required>
                                    <option value="">Seleccionar…</option>
                                    @foreach($companies as $company)<option value="{{ $company->id }}">{{ $company->name }} ({{ $company->short_name }})</option>@endforeach
                                </x-select>
                            @endif
                            @if($editingId && $vehicleOwnership === 'personal')
                                <x-select label="Persona responsable de los RFID" wire:model="vehicleResponsibleId" :disabled="!auth()->user()->can('rfid.assign')">
                                    <option value="">Sin cambios</option>
                                    @foreach($vehicleResponsibles as $responsible)<option value="{{ $responsible->id }}">{{ $responsible->name }} · {{ $responsible->employee_number }}</option>@endforeach
                                </x-select>
                                <p class="muted small">Vincula la persona a los RFID locales vigentes del vehículo y conserva el historial. No modifica HikCentral ni envía permisos a equipos. Si hay envíos registrados, use revocación y nueva asignación en RFID.</p>
                            @endif
                            <x-input label="Fotografía (opcional)" type="file" wire:model="vehiclePhoto" accept="image/jpeg,image/png,image/webp" autofocus />
                        </div>
                        <div wire:loading wire:target="vehiclePhoto" class="muted small">Cargando fotografía…</div>
                        @if($vehiclePhoto && $vehiclePhoto->isPreviewable())
                            <img class="vehicle-photo-preview" src="{{ $vehiclePhoto->temporaryUrl() }}" alt="Vista previa de la fotografía del vehículo">
                        @else
                            <img class="vehicle-photo-preview" src="{{ $editingId && $currentVehiclePhotoPath ? route('vehicles.photo', $editingId) : asset('images/default-vehicle.svg') }}" alt="Vista previa de la fotografía del vehículo">
                        @endif
                        <div class="actions"><button wire:loading.attr="disabled">Guardar</button><button type="button" class="secondary" wire:click="closeVehicleModal">Cancelar</button></div>
                    </form>
                </div>
            </div>
        @endif
    @elseif($section === 'inactive-rfid')
        <section class="card">
            <x-input label="Buscar RFID" wire:model.live.debounce.400ms="search" />
            <p class="muted">RFID que ya no están ligados a ninguna persona en HikCentral. Su asignación se revocó y se envió la baja a los dispositivos. Se reactivan si vuelven a aparecer en HikCentral.</p>
            <div class="table-wrap"><table><thead><tr><th>Número RFID</th><th>Uso</th><th>Último titular</th><th>Eliminado</th></tr></thead><tbody>
                @forelse($rows as $row)
                    @php($last = $row->assignments->first())
                    <tr wire:key="inactive-rfid-{{ $row->id }}"><td>{{ $row->number }}</td><td>{{ $row->for_vehicles ? 'Para vehículos' : 'General' }}</td><td>{{ $last?->person?->name ?? $last?->vehicle?->plate ?? '—' }}</td><td>{{ \App\Support\Settings::local($row->removed_at) }}</td></tr>
                @empty<tr><td colspan="4" class="empty">No hay RFID inactivos.</td></tr>@endforelse
            </tbody></table></div>{{ $rows->links() }}
        </section>
    @elseif(in_array($section, ['rfid-tags', 'rfid-tags-people', 'rfid-tags-vehicles', 'rfid-tags-unassigned']))
        <section class="card">
            <div class="toolbar">
                <x-input label="Buscar RFID" wire:model.live.debounce.400ms="search" />
                @if(in_array($section, ['rfid-tags', 'rfid-tags-unassigned'])) @can('rfid.create')<button type="button" wire:click="createRfid">+ Añadir RFID</button>@endcan @endif
            </div>
            @if($section === 'rfid-tags-unassigned')<p class="muted small">Sin asignación RFID vigente. Una tarjeta reservada para HikCentral puede aparecer aquí sin estar disponible para reutilizarse.</p>@endif
            <div class="table-wrap"><table><thead><tr><th>Número RFID</th><th>Uso</th>@if($section === 'rfid-tags-people')<th>Persona asignada</th>@endif<th>Vehículo asignado</th>@if($section === 'rfid-tags-vehicles')<th>Número económico</th><th>Persona asignada</th>@endif<th>Fecha de registro</th></tr></thead><tbody>
                @forelse($rows as $row)
                    <tr wire:key="rfid-tag-{{ $row->id }}"><td>{{ $row->number }}</td><td>@if($row->for_vehicles)<span class="badge">Para vehículos</span>@else<span class="muted">General</span>@endif</td>@if($section === 'rfid-tags-people')<td>{{ $row->activeAssignment?->person?->name ?? '—' }}</td>@endif<td>{{ collect([$row->activeAssignment?->vehicle?->plate, $row->hikcentralVehicle?->plate])->filter(fn ($plate) => $plate !== null)->uniqueStrict()->implode(', ') }}</td>
                        @if($section === 'rfid-tags-vehicles')
                            @php($assignedVehicle = $row->activeAssignment?->vehicle)
                            <td>{{ $assignedVehicle?->economic_number ?? '' }}</td>
                            <td>{{ ($assignedVehicle?->assignments ?? collect())->pluck('person.name')->filter(fn ($name) => $name !== null)->uniqueStrict()->implode(', ') }}</td>
                        @endif
                        <td>{{ \App\Support\Settings::local($row->created_at) }}</td>
                    </tr>
                @empty<tr><td colspan="{{ $section === 'rfid-tags-people' ? 5 : ($section === 'rfid-tags-vehicles' ? 6 : 4) }}" class="empty">{{ $section === 'rfid-tags' ? 'No hay RFID registrados.' : 'No hay RFID para mostrar.' }}</td></tr>@endforelse
            </tbody></table></div>{{ $rows->links() }}
        </section>
        @if($showRfidModal)
            <div class="modal-backdrop" wire:click.self="closeRfidModal" wire:keydown.escape.window="closeRfidModal">
                <div class="modal" role="dialog" aria-modal="true" aria-labelledby="rfid-modal-title">
                    <div class="modal-header">
                        <h2 id="rfid-modal-title">Añadir RFID</h2>
                        <button type="button" class="modal-close" wire:click="closeRfidModal" aria-label="Cerrar">&times;</button>
                    </div>
                    <form wire:submit="saveRfid">
                        @if($errors->any())<div role="alert" class="alert error"><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
                        <p class="muted">El número se conserva como texto, incluidos los ceros iniciales. Registrar un RFID no lo asigna ni lo envía a los dispositivos.</p>
                        <x-input label="Número de tarjeta RFID (decimal)" wire:model="number" required pattern="[0-9]{1,32}" maxlength="32" autofocus />
                        @if($companies->isNotEmpty())
                            <x-select label="Empresa" wire:model="rfidCompanyId" :required="!auth()->user()->hasRole('Administrador')">
                                <option value="">{{ auth()->user()->hasRole('Administrador') ? 'Sin empresa' : 'Seleccionar…' }}</option>
                                @foreach($companies as $company)<option value="{{ $company->id }}">{{ $company->name }} ({{ $company->short_name }})</option>@endforeach
                            </x-select>
                        @endif
                        <div class="actions"><button wire:loading.attr="disabled">Guardar</button><button type="button" class="secondary" wire:click="closeRfidModal">Cancelar</button></div>
                    </form>
                </div>
            </div>
        @endif
    @elseif($section === 'rfid')
        @if($showAssignmentModal)
            <div class="modal-backdrop" wire:click.self="closeAssignmentModal" wire:keydown.escape.window="closeAssignmentModal">
                <div class="modal" role="dialog" aria-modal="true" aria-labelledby="assignment-modal-title">
                    <div class="modal-header">
                        <h2 id="assignment-modal-title">Añadir asignación RFID</h2>
                        <button type="button" class="modal-close" wire:click="closeAssignmentModal" aria-label="Cerrar">&times;</button>
                    </div>
            <p class="muted">El número se conserva como texto, incluidos los ceros iniciales. Una tarjeta solo puede tener una asignación activa. Para enviarla, el número de empleado debe existir en el equipo: SmartGate no altera planes ni concede permisos de apertura.</p>
            <form wire:submit="assign">
                @if($errors->any())<div role="alert" class="alert error"><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
                <div class="form-grid">
                    <x-select label="RFID registrado" wire:model="number" required>
                        <option value="">Seleccionar…</option>
                        @foreach($rfidTags as $item)<option value="{{ $item->number }}">{{ $item->number }}{{ $item->for_vehicles ? ' · vehículo' : '' }}</option>@endforeach
                    </x-select>
                    <x-input label="Buscar persona por nombre" wire:model.live.debounce.300ms="personSearch" />
                    <x-select label="Persona responsable" wire:model="personId">
                        <option value="">Sin persona (solo vehículos de la empresa)</option>
                        @foreach($assignmentPeople as $item)<option value="{{ $item->id }}">{{ $item->employee_number }} · {{ $item->name }}</option>@endforeach
                    </x-select>
                    <x-select label="Vehículo (opcional)" wire:model="vehicleId"><option value="">Sin vehículo</option>@foreach($vehicles->where('active', true) as $item)<option value="{{ $item->id }}">{{ $item->plate }} · {{ \App\Models\Vehicle::OWNERSHIP_TYPES[$item->ownership] ?? 'Sin tipo' }}</option>@endforeach</x-select>
                </div>
                <p class="muted">Un vehículo personal se asigna junto con su persona responsable; un vehículo de la empresa se asigna sin persona y solo de forma local.</p>
                <fieldset><legend>Enviar a dispositivos habilitados</legend>
                    @forelse($devices->where('write_enabled', true) as $item)
                        <label class="check"><input type="checkbox" wire:model="deviceIds" value="{{ $item->id }}">{{ $item->name }} · {{ $item->location }}</label>
                    @empty<p class="muted">Sin dispositivos habilitados: la asignación será solamente local.</p>@endforelse
                </fieldset>
                <div class="actions"><button wire:loading.attr="disabled">Asignar RFID</button><button type="button" class="secondary" wire:click="closeAssignmentModal">Cancelar</button></div>
            </form>
                </div>
            </div>
        @endif
        <section class="card">
            <div class="toolbar">
                <h2>Historial de asignaciones</h2>
                @can('rfid.assign')<button type="button" wire:click="createAssignment">+ Añadir asignación</button>@endcan
            </div>
            <div class="table-wrap"><table><thead><tr><th>RFID</th><th>Persona</th><th>Vehículo</th><th>Desde</th><th>Revocada</th><th></th></tr></thead><tbody>
                @forelse($rows as $row)<tr wire:key="assignment-{{ $row->id }}"><td>{{ $row->tag->number }}</td><td>{{ $row->person?->name ?? '—' }}</td><td>{{ $row->vehicle?->plate ?? '—' }}</td><td>{{ \App\Support\Settings::local($row->assigned_at) }}</td><td>{{ $row->revoked_at ? \App\Support\Settings::local($row->revoked_at) : 'Activa' }}</td><td>@can('rfid.revoke')@unless($row->revoked_at)<button class="danger" wire:click="revoke({{ $row->id }})" data-confirm="¿Revocar este RFID y solicitar la baja en todos sus equipos?">Revocar</button>@endunless @endcan</td></tr>
                @empty<tr><td colspan="6" class="empty">No hay asignaciones.</td></tr>@endforelse
            </tbody></table></div>{{ $rows->links() }}
        </section>
        <section class="card">
            <h2>Confirmaciones por dispositivo · últimas 100 operaciones</h2>
            <p class="muted">pending = en cola · applied = confirmado · failed = error · cancelled = alta cancelada por revocación.</p>
            <div class="table-wrap"><table><thead><tr><th>RFID</th><th>Equipo</th><th>Operación</th><th>Estado</th><th>Detalle</th><th></th></tr></thead><tbody>
                @forelse($provisionings as $item)<tr wire:key="provisioning-{{ $item->id }}"><td>{{ $item->assignment->tag->number }}</td><td>{{ $item->device->name }}</td><td>{{ $item->operation }}</td><td><span class="badge">{{ $item->status }}</span></td><td>{{ $item->last_error }}</td><td>@if($item->status === 'failed' && auth()->user()->can('rfid.retry'))<button class="secondary" wire:click="retryProvisioning({{ $item->id }})">Reintentar</button>@endif</td></tr>
                @empty<tr><td colspan="6" class="empty">No hay operaciones remotas.</td></tr>@endforelse
            </tbody></table></div>
        </section>
    @elseif($section === 'companies')
        <section class="card">
            <div class="toolbar">
                <x-input label="Buscar por nombre, nombre corto o ubicación" wire:model.live.debounce.400ms="search" />
                @if(auth()->user()->hasRole('Administrador') && auth()->user()->can('companies.create'))<button type="button" wire:click="createCompany">+ Añadir empresa</button>@endif
            </div>
            <div class="table-wrap">
                <table>
                    <thead><tr><th>Nombre</th><th>Nombre corto</th><th>Grupos HikCentral</th><th>Ubicación</th><th>Acciones</th></tr></thead>
                    <tbody>
                        @forelse($rows as $row)
                            @php($mapsUrl = \App\Support\GoogleMapsLocation::url($row->location ?? ''))
                            <tr wire:key="company-{{ $row->id }}">
                                <td>{{ $row->name }}</td>
                                <td>{{ $row->short_name }}</td>
                                <td>{{ $row->hikcentralGroups->map(fn ($group) => $group->name.($group->removed_at ? ' (inactivo)' : ''))->implode(', ') ?: '—' }}</td>
                                <td>
                                    @if($row->location === null || $row->location === '')
                                        <span class="muted">—</span>
                                    @elseif($mapsUrl !== $row->location)
                                        <div class="wrap-anywhere">{{ $row->location }}</div>
                                    @endif
                                    @if($mapsUrl)
                                        <a class="badge" href="{{ $mapsUrl }}" target="_blank" rel="noopener noreferrer">Ver en Google Maps</a>
                                    @endif
                                </td>
                                <td>
                                    <div class="actions">
                                        @can('companies.edit')<button type="button" class="secondary" wire:click="editCompany({{ $row->id }})">Editar</button>@endcan
                                        @if(auth()->user()->hasRole('Administrador') && auth()->user()->can('companies.delete'))<button type="button" class="danger" wire:click="deleteCompany({{ $row->id }})" data-confirm="¿Eliminar esta empresa del catálogo?" wire:loading.attr="disabled" wire:target="deleteCompany">Eliminar</button>@endif
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="empty">No se encontraron empresas.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            {{ $rows->links() }}
        </section>
        @if($showCompanyModal)
            <div class="modal-backdrop" wire:click.self="closeCompanyModal" wire:keydown.escape.window="closeCompanyModal">
                <div class="modal" role="dialog" aria-modal="true" aria-labelledby="company-modal-title">
                    <div class="modal-header">
                        <h2 id="company-modal-title">{{ $editingId ? 'Editar empresa' : 'Añadir empresa' }}</h2>
                        <button type="button" class="modal-close" wire:click="closeCompanyModal" aria-label="Cerrar">&times;</button>
                    </div>
                    <form wire:submit="saveCompany">
                        @if($errors->any())<div role="alert" class="alert error"><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
                        <div class="form-grid">
                            <x-input label="Nombre" wire:model="name" required maxlength="255" autofocus />
                            <x-input label="Nombre corto" wire:model="companyShortName" required maxlength="255" />
                            <x-input label="Ubicación (opcional)" wire:model="location" :maxlength="\App\Support\GoogleMapsLocation::MAX_URL_LENGTH" aria-describedby="company-location-help" />
                        </div>
                        <p id="company-location-help" class="muted small">Escriba una dirección completa, use coordenadas (latitud, longitud) o pegue el enlace que obtiene en Google Maps con Compartir → Copiar enlace.</p>
                        @if(auth()->user()->hasRole('Administrador'))
                            <fieldset>
                                <legend>Grupos de HikCentral (opcional)</legend>
                                @forelse($companyHikcentralGroups as $group)
                                    <label class="check"><input type="checkbox" wire:model="companyHikcentralGroupIds" value="{{ $group->id }}"> {{ $group->name }} ({{ $group->hikcentral_index_code }}){{ $group->removed_at ? ' · inactivo' : '' }}</label>
                                @empty<p class="muted">No hay grupos de HikCentral disponibles para asignar.</p>@endforelse
                            </fieldset>
                            <p class="muted small">Las personas de los grupos seleccionados se asignan automáticamente a esta empresa, incluso si ya pertenecen a otra. No incluye subgrupos salvo que también se seleccionen.</p>
                            <p class="muted small">Los grupos configurados para vehículos o bajas no se muestran; las asociaciones existentes se conservan.</p>
                        @endif
                        <div class="actions">
                            <button type="submit" wire:loading.attr="disabled">Guardar</button>
                            <button type="button" class="secondary" wire:click="closeCompanyModal">Cancelar</button>
                        </div>
                    </form>
                </div>
            </div>
        @endif
    @elseif($section === 'devices')
        <div class="alert">ISAPI requiere validación por modelo y firmware. No active lectura/escritura hasta probar en un equipo de ensayo. El DS-K2801 puede requerir otro protocolo o SDK; su compatibilidad no está confirmada.</div>
        @if(($editingId && auth()->user()->can('devices.edit')) || (!$editingId && auth()->user()->can('devices.create')))
        @if($editingId)
            <div class="modal-backdrop" wire:click.self="resetForm" wire:keydown.escape.window="resetForm">
                <div class="modal" role="dialog" aria-modal="true" aria-labelledby="device-modal-title">
                    <div class="modal-header">
                        <h2 id="device-modal-title">Editar dispositivo</h2>
                        <button type="button" class="modal-close" wire:click="resetForm" aria-label="Cerrar">&times;</button>
                    </div>
                    <p class="muted">Para cambiar únicamente la empresa, selecciónala y guarda sin volver a capturar la conexión ISAPI.</p>
        @else
        <section class="card">
            <h2>Registrar dispositivo</h2>
        @endif
            <form wire:submit="saveDevice">
                @if($editingId && $errors->any())<div role="alert" class="alert error"><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
                <div class="form-grid">
                    <x-input label="Nombre del equipo" wire:model="name" required />
                    <x-input label="Modelo y firmware" wire:model="model" list="device-models" required />
                    <datalist id="device-models"><option>DS-K1T671TM-3XF</option><option>DS-K1T342MFWX-E1</option><option>DS-K1T341CMFW</option><option>DS-K280120220621V</option></datalist>
                    <x-input label="URL base (https://host:puerto)" wire:model="baseUrl" type="url" :required="!$editingId" />
                    <x-input label="Usuario del equipo" wire:model="username" autocomplete="off" :required="!$editingId" />
                    <x-input :label="$editingId ? 'Contraseña (vacía = sin cambios)' : 'Contraseña'" wire:model="password" type="password" autocomplete="new-password" />
                    <x-input label="Ubicación / punto de acceso" wire:model="location" :required="!$editingId" />
                    <x-select label="Sentido del punto de lectura" wire:model="direction"><option value="unknown">No determinado</option><option value="entry">Entrada</option><option value="exit">Salida</option></x-select>
                    @if($companies->isNotEmpty())
                        <x-select label="Empresa" wire:model="companyId" :required="$companies->count() >= 2">
                            <option value="">{{ $companies->count() === 1 ? 'Automática: '.$companies->first()->name : 'Seleccionar…' }}</option>
                            @foreach($companies as $company)<option value="{{ $company->id }}">{{ $company->name }} ({{ $company->short_name }})</option>@endforeach
                        </x-select>
                    @endif
                </div>
                <div class="actions"><button wire:loading.attr="disabled">Guardar</button><button class="secondary" type="button" wire:click="resetForm">{{ $editingId ? 'Cancelar' : 'Limpiar' }}</button></div>
            </form>
        @if($editingId)
                </div>
            </div>
        @else
        </section>
        @endif
        @endif
        @if(auth()->user()->hasRole('Administrador') && auth()->user()->can('devices.create'))
        <section class="card">
            <h2>Disponibles en HikCentral</h2>
            <p class="muted">Equipos obtenidos en la última sincronización de HikCentral. No forman parte del sistema hasta que los agregue; después complete su URL ISAPI, credenciales y ubicación.@if($companies->count() === 1) Se asignarán a la empresa <strong>{{ $companies->first()->name }}</strong>.@elseif($companies->count() >= 2) Elija la empresa de cada equipo antes de agregarlo.@endif</p>
            <div class="table-wrap"><table><thead><tr><th>Equipo</th><th>Modelo / serie</th><th>IP / estado</th><th>Protocolo</th>@if($companies->count() >= 2)<th>Empresa</th>@endif<th></th></tr></thead><tbody>
                @forelse($hikcentralDevices as $item)<tr wire:key="hikcentral-device-{{ $item->id }}"><td>{{ $item->name }}<br><small>ID {{ $item->index_code }}</small></td><td>{{ \App\Services\ImportInterfaceHDevice::modelFromSerial($item->code) ?? '—' }}@if($item->code)<br><small>{{ $item->code }}</small>@endif</td><td>{{ $item->ip_address ? $item->ip_address.($item->port ? ':'.$item->port : '') : '—' }}@if($item->online !== null)<br><small>{{ $item->online ? 'En línea' : 'Fuera de línea' }}</small>@endif</td><td>{{ $item->treaty_type ?? '—' }}</td>@if($companies->count() >= 2)<td><select aria-label="Empresa de {{ $item->name }}" wire:model="pendingCompany.{{ $item->id }}"><option value="">Seleccionar…</option>@foreach($companies as $company)<option value="{{ $company->id }}">{{ $company->short_name }}</option>@endforeach</select></td>@endif<td><button wire:click="addHikcentralDevice({{ $item->id }})">Agregar</button></td></tr>
                @empty<tr><td colspan="{{ $companies->count() >= 2 ? 6 : 5 }}" class="empty">No hay equipos pendientes. Habilite «Dispositivos» en la sincronización de HikCentral (Configuración › HikCentral).</td></tr>@endforelse
            </tbody></table></div>
        </section>
        @endif
        @can('devices.view')
        <section class="card">
            <h2>Lectores</h2>
            <p class="muted">Los lectores de cada equipo se detectan automáticamente con los eventos recibidos (HikCentral no permite listarlos). Defina cuál registra entradas y cuál salidas; el sentido se propone a partir del nombre del lector. Si un lector queda «No determinado» se usa el sentido del dispositivo. Al cambiarlo se corrigen también los movimientos ya registrados de ese lector. Vincule en Pareja de carril los lectores enfrentados del mismo equipo para agrupar sus lecturas de vehículos.</p>
            @error('readerPair')<div role="alert" class="alert error">{{ $message }}</div>@enderror
            <div class="table-wrap"><table><thead><tr><th>Equipo</th><th>Puerta</th><th>Lector</th><th>Último evento</th><th>Sentido</th><th>Pareja de carril</th></tr></thead><tbody>
                @forelse($deviceReaders as $reader)<tr wire:key="reader-{{ $reader->id }}"><td>{{ $reader->device->name }}</td><td>{{ $reader->door_name ?? '—' }}</td><td>{{ $reader->label() }}<br><small>ID {{ $reader->external_id }}</small></td><td>{{ $reader->last_seen_at ? \App\Support\Settings::local($reader->last_seen_at) : '—' }}</td>
                    <td><select aria-label="Sentido de {{ $reader->label() }}" wire:change="setReaderDirection({{ $reader->id }}, $event.target.value)" @disabled(!auth()->user()->can('devices.edit'))>@foreach(\App\Models\DeviceReader::DIRECTIONS as $value => $label)<option value="{{ $value }}" @selected($reader->direction === $value)>{{ $label }}</option>@endforeach</select></td>
                    <td><select aria-label="Pareja de carril de {{ $reader->label() }}" wire:change="setReaderPair({{ $reader->id }}, $event.target.value)" wire:loading.attr="disabled" wire:target="setReaderPair" @disabled(!auth()->user()->can('devices.edit'))><option value="">Sin pareja</option>@foreach($deviceReaders->where('device_id', $reader->device_id) as $candidate)@if($candidate->id !== $reader->id && ($candidate->paired_reader_id === null || (int) $candidate->paired_reader_id === $reader->id))<option value="{{ $candidate->id }}" @selected((int) $reader->paired_reader_id === $candidate->id)>{{ $candidate->label() }} · {{ $candidate->door_name ?? 'Sin puerta' }}</option>@endif @endforeach</select></td></tr>
                @empty<tr><td colspan="6" class="empty">Aún no se han detectado lectores. Aparecerán al recibir eventos de los equipos.</td></tr>@endforelse
            </tbody></table></div>
        </section>
        @endcan
        <section class="card">
            <div class="table-wrap"><table><thead><tr><th>Equipo</th><th>Modelo</th><th>IP / estado</th><th>Ubicación</th><th>Lectura / escritura</th><th>Última lectura</th><th>Error</th><th></th></tr></thead><tbody>
                @forelse($rows as $row)<tr wire:key="device-{{ $row->id }}"><td>{{ $row->name }}<br><small>{{ $row->base_url ?? 'Sin URL ISAPI' }}</small>@if($row->source)<br><span class="badge">{{ $row->source === 'hikcentral' ? 'HikCentral' : 'interfazH' }}</span>@endif</td><td>{{ $row->model }}@if($row->serial)<br><small>{{ $row->serial }}</small>@endif</td><td>{{ $row->ip_address ? $row->ip_address.($row->port ? ':'.$row->port : '') : '—' }}@if($row->online !== null)<br><small>{{ $row->online ? 'En línea' : 'Fuera de línea' }}</small>@endif</td><td>{{ $row->location ?: '—' }}<br><small>{{ \App\Models\DeviceReader::DIRECTIONS[$row->direction] ?? $row->direction }} · {{ $row->readers_count }} {{ $row->readers_count === 1 ? 'lector' : 'lectores' }}</small><br><small>{{ $row->company?->name ?? 'Sin empresa' }}</small></td><td>{{ $row->read_enabled ? 'Sí' : 'No' }} / {{ $row->write_enabled ? 'Sí' : 'No' }}</td><td>{{ $row->last_polled_at ? \App\Support\Settings::local($row->last_polled_at) : 'Sin lectura' }}</td><td>{{ $row->last_error }}</td><td><div class="actions">@can('devices.edit')<button class="secondary" wire:click="editDevice({{ $row->id }})">Editar</button>@endcan @if($row->read_enabled && auth()->user()->can('devices.poll'))<button wire:click="poll({{ $row->id }})">Leer eventos</button>@endif @foreach(['read_enabled' => 'lectura', 'write_enabled' => 'escritura'] as $field => $label) @if(auth()->user()->can($row->$field ? 'devices.deactivate' : 'devices.reactivate'))<button class="secondary" wire:click="setDeviceEnabled({{ $row->id }}, '{{ $field }}', {{ $row->$field ? 'false' : 'true' }})" @if(!$row->$field) data-confirm="Confirme que {{ $label }} ISAPI fue validada para este equipo." @endif>{{ $row->$field ? 'Desactivar' : 'Activar' }} {{ $label }}</button>@endif @endforeach @can('devices.delete')<button class="danger" wire:click="deleteDevice({{ $row->id }})" data-confirm="¿Eliminar este dispositivo de SmartGate? Si sigue en HikCentral volverá a la lista de disponibles. Solo es posible si no tiene movimientos ni envíos de RFID." wire:loading.attr="disabled" wire:target="deleteDevice">Eliminar</button>@endcan</div></td></tr>
                @empty<tr><td colspan="8" class="empty">Registre sus puntos de acceso.</td></tr>@endforelse
            </tbody></table></div>{{ $rows->links() }}
        </section>
    @elseif($section === 'cameras')
        <livewire:camera-manager />
    @elseif(in_array($section, ['groups', 'inactive-groups']))
        <section class="card">
            <x-input label="Buscar grupo" wire:model.live.debounce.400ms="search" />
            <p class="muted">{{ $section === 'groups' ? 'Grupos recibidos de interfazH o HikCentral. El ID externo corresponde al identificador del sistema de origen.' : 'Grupos que ya no existen en HikCentral. Se reactivan automáticamente si vuelven a aparecer en la sincronización.' }}</p>
            <div class="table-wrap"><table><thead><tr><th>Grupo</th><th>Grupo padre</th><th>Origen</th><th>ID externo</th><th>Personas</th>@if($section === 'inactive-groups')<th>Eliminado</th>@endif</tr></thead><tbody>
                @forelse($rows as $row)
                    <tr wire:key="group-{{ $row->id }}"><td>{{ $row->name }}</td><td>{{ $row->parent?->name ?? '—' }}</td><td>{{ $row->source }}</td><td>{{ $row->hikcentral_index_code ?? $row->external_id }}</td><td>{{ $row->people_count }}</td>@if($section === 'inactive-groups')<td>{{ \App\Support\Settings::local($row->removed_at) }}</td>@endif</tr>
                @empty<tr><td colspan="6" class="empty">{{ $section === 'groups' ? 'No hay grupos para mostrar.' : 'No hay grupos inactivos.' }}</td></tr>@endforelse
            </tbody></table></div>{{ $rows->links() }}
        </section>
    @elseif($section === 'integrations')
        @if(auth()->user()->can('integrations.configure') && auth()->user()->can('settings.integration'))
            <section class="card">
                <h2>Configuración de HikCentral</h2>
                <p class="muted">Configure el acceso a OpenAPI Artemis. Los ajustes guardados tienen prioridad sobre las variables del servidor. La Key y el Secret se almacenan cifrados y no se muestran al volver a abrir esta pantalla.</p>
                <form wire:submit="saveHikcentral">
                    <div class="form-grid">
                        <x-input label="URL de HikCentral" type="url" wire:model="hikcentralUrl" placeholder="https://hikcentral.interno:443" required />
                        <x-input label="Key (AppKey)" type="password" wire:model="hikcentralKey" autocomplete="new-password" :placeholder="$hikcentralKeySet ? 'Configurada; deje vacío para conservar' : 'Capture la AppKey'" />
                        <x-input label="Secret (AppSecret)" type="password" wire:model="hikcentralSecret" autocomplete="new-password" :placeholder="$hikcentralSecretSet ? 'Configurado; deje vacío para conservar' : 'Capture el AppSecret'" />
                        <x-input label="Usuario de HikCentral (userId, requerido para altas de vehículos)" wire:model="hikcentralUserId" maxlength="255" />
                        <x-input label="Archivo de certificados CA (opcional)" wire:model="hikcentralCaBundle" placeholder="/ruta/ca-interna.pem" />
                        <x-input label="Huella del certificado autofirmado (opcional)" wire:model="hikcentralTlsPin" placeholder="sha256//..." />
                    </div>
                    <p class="muted small">La URL admite únicamente HTTPS, host y puerto opcional, sin /artemis. El archivo CA debe ser legible por el servidor web y los workers; déjelo vacío para usar los certificados de confianza del sistema.</p>
                    <p class="muted small">HikCentral suele usar un certificado autofirmado emitido para 127.0.0.1. Para conectarse como TGuard sin aceptar cualquier certificado, use <strong>Obtener huella</strong> y guarde: SmartGate solo aceptará la llave pública con esa huella SHA-256 y rechazará cualquier otra. Déjela vacía para exigir un certificado de confianza válido para el host.</p>
                    <div class="actions">
                        <button type="button" class="secondary" wire:click="fetchHikcentralPin" wire:loading.attr="disabled" wire:target="fetchHikcentralPin">Obtener huella</button>
                        <button wire:loading.attr="disabled" wire:target="saveHikcentral">Guardar configuración</button>
                    </div>
                </form>
            </section>
        @endif
        <section class="card">
            <h2>Sincronización de HikCentral</h2>
            <p>Marque qué recursos desea traer y configure su frecuencia en minutos. Use 0 para sincronizar solo de forma manual (60 = cada hora, 1440 = cada día).</p>
            <p class="muted small">Las tarjetas ligadas a cada persona en HikCentral, sus fotos y vínculos a grupos se aplican únicamente a personas ya vinculadas con HikCentral. No se borran registros ni se envían tarjetas a dispositivos. Los eventos se leen solo de las puertas de dispositivos agregados al sistema y se registran en Movimientos.</p>
            <form wire:submit="saveHikcentralSync">
                <div class="form-grid">
                    @foreach(\App\Models\HikCentralSync::RESOURCES as $key => $label)
                        @php($sync = $hikcentralSyncStatus[$key])
                        <fieldset>
                            <legend>{{ $label }}</legend>
                            @if(auth()->user()->can('integrations.configure') && auth()->user()->can('settings.integration'))
                                <label class="check"><input type="checkbox" wire:model="hikcentralSync.{{ $key }}.enabled"> Habilitar {{ mb_strtolower($label) }}</label>
                                <x-input label="Frecuencia (minutos)" type="number" min="0" :max="\App\Models\HikCentralSync::MAX_INTERVAL" step="1" wire:model="hikcentralSync.{{ $key }}.minutes" required />
                            @else
                                <p>{{ ! $sync->enabled ? 'Deshabilitado' : ($sync->interval_minutes === 0 ? 'Solo manual' : 'Cada '.$sync->interval_minutes.' minutos') }}</p>
                            @endif
                            <span class="muted small">Último intento: {{ $sync->last_started_at ? \App\Support\Settings::local($sync->last_started_at) : 'Sin intentos' }}</span>
                        </fieldset>
                    @endforeach
                </div>
                <fieldset>
                    <legend>Tipos de evento a leer</legend>
                    <p class="muted small">HikCentral exige indicar el tipo de evento; cada tipo seleccionado genera consultas adicionales.</p>
                    @foreach(\App\Support\HikCentralEventTypes::CATALOG as $category => $types)
                        <p><strong>{{ $category }}</strong></p>
                        <div class="form-grid">
                            @foreach($types as $code => $typeLabel)
                                @if(auth()->user()->can('integrations.configure') && auth()->user()->can('settings.integration'))
                                    <label class="check"><input type="checkbox" value="{{ $code }}" wire:model="hikcentralEventTypes"> {{ $typeLabel }} <small class="muted">({{ $code }})</small></label>
                                @else
                                    @if(in_array((string) $code, $hikcentralEventTypes, true))<span>{{ $typeLabel }} <small class="muted">({{ $code }})</small></span>@endif
                                @endif
                            @endforeach
                        </div>
                    @endforeach
                </fieldset>
                <div class="actions">
                    @if(auth()->user()->can('integrations.configure') && auth()->user()->can('settings.integration'))
                        <button type="submit" class="secondary" wire:loading.attr="disabled">Guardar preferencias</button>
                    @endif
                    @can('integrations.sync')<button type="button" wire:click="syncHikcentralNow" wire:loading.attr="disabled" data-confirm="¿Sincronizar ahora los recursos habilitados según las preferencias guardadas?">Sincronizar ahora</button>@endcan
                </div>
            </form>
        </section>
        <section class="card">
            <h2>Grupo de bajas</h2>
            <p>Las personas que pertenezcan a este grupo de HikCentral, o a sus subgrupos, se darán de baja en SmartGate. Sus tarjetas RFID activas pasarán a inactivas y se solicitará su eliminación en los equipos.</p>
            <p class="muted small">Se aplica al guardar y en cada sincronización de grupos. Si una persona sale del grupo, se reactiva, pero sus tarjetas no se reasignan automáticamente.</p>
            @if(auth()->user()->can('integrations.configure') && auth()->user()->can('settings.integration'))
                <form wire:submit="saveHikcentralInactiveGroup">
                    <div class="form-grid">
                        <x-select label="Grupo de HikCentral para bajas" wire:model="hikcentralInactiveGroup">
                            <option value="">Sin grupo de bajas</option>
                            @foreach($hikcentralGroups as $hikGroup)
                                <option value="{{ $hikGroup->hikcentral_index_code }}" wire:key="inactive-group-{{ $hikGroup->id }}">{{ $hikGroup->name }}</option>
                            @endforeach
                        </x-select>
                    </div>
                    @if($hikcentralGroups->isEmpty())<p class="muted small">Sincronice los grupos de HikCentral para poder elegir uno.</p>@endif
                    <div class="actions"><button type="submit" wire:loading.attr="disabled" wire:target="saveHikcentralInactiveGroup" data-confirm="Las personas de este grupo se darán de baja y sus tarjetas se desactivarán. ¿Continuar?">Guardar grupo de bajas</button></div>
                </form>
            @else
                <p>{{ $hikcentralGroups->firstWhere('hikcentral_index_code', $hikcentralInactiveGroup)?->name ?? 'Sin grupo de bajas' }}</p>
            @endif
        </section>
        <section class="card">
            <h2>Grupo de vehículos</h2>
            <p>Los registros de este grupo de HikCentral, o de sus subgrupos, representan vehículos. Al sincronizar Personas o Grupos se incorporan al catálogo de vehículos sin clasificar ni empresa; un administrador debe completar esos datos. No se listan en Personal y sus tarjetas se registran como <strong>tags de vehículo</strong> en la sincronización de Tarjetas; si corresponden a un vehículo de empresa activo, el tag se le asigna automáticamente.</p>
            <p class="muted small">Un tag de vehículo solo puede asignarse a un vehículo (solo o junto con su persona responsable). Se aplica al guardar y en cada sincronización de grupos.</p>
            @if(auth()->user()->can('integrations.configure') && auth()->user()->can('settings.integration'))
                <form wire:submit="saveHikcentralVehicleGroup">
                    <div class="form-grid">
                        <x-select label="Grupo de HikCentral para vehículos" wire:model="hikcentralVehicleGroup">
                            <option value="">Sin grupo de vehículos</option>
                            @foreach($hikcentralGroups as $hikGroup)
                                <option value="{{ $hikGroup->hikcentral_index_code }}" wire:key="vehicle-group-{{ $hikGroup->id }}">{{ $hikGroup->name }}</option>
                            @endforeach
                        </x-select>
                    </div>
                    @if($hikcentralGroups->isEmpty())<p class="muted small">Sincronice los grupos de HikCentral para poder elegir uno.</p>@endif
                    <div class="actions"><button type="submit" wire:loading.attr="disabled" wire:target="saveHikcentralVehicleGroup">Guardar grupo de vehículos</button></div>
                </form>
            @else
                <p>{{ $hikcentralGroups->firstWhere('hikcentral_index_code', $hikcentralVehicleGroup)?->name ?? 'Sin grupo de vehículos' }}</p>
            @endif
        </section>
        <p class="muted small">Los resultados de cada sincronización se consultan en <a href="{{ route('logs-hikcentral') }}">Logs › Logs de sync de HikCentral</a>.</p>
    @elseif($section === 'logs-hikcentral')
        <section class="card">
            <div class="toolbar">
                <h2>Últimos intentos de sincronización</h2>
                <button type="button" class="secondary" wire:click="$refresh" wire:loading.attr="disabled">Actualizar historial</button>
            </div>
            <p class="muted small">Se muestran los 20 resultados más recientes. Cada fila corresponde a un recurso; los trabajos en cola aparecen cuando registran un resultado.</p>
            <div class="table-wrap">
                <table aria-label="Historial de sincronización de HikCentral">
                    <thead><tr><th scope="col">Fecha del resultado</th><th scope="col">Recurso</th><th scope="col">Ejecución</th><th scope="col">Estado</th><th scope="col">Resultado</th></tr></thead>
                    <tbody>
                        @forelse($hikcentralSyncHistory as $attempt)
                            <tr wire:key="hikcentral-sync-result-{{ $attempt['id'] }}">
                                <td>{{ $attempt['date'] }}</td>
                                <td>{{ $attempt['resource'] }}</td>
                                <td>{{ $attempt['execution'] }}</td>
                                <td><span class="badge">{{ $attempt['state'] }}</span></td>
                                <td>
                                    @foreach($attempt['details'] as $detail)
                                        <div>{{ $detail }}</div>
                                    @endforeach
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="empty">Aún no hay resultados de sincronización registrados.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    @elseif($section === 'interfaceh')
        <section class="card">
            <h2>Token de acceso de interfazH</h2>
            <p>Este token autoriza a interfazH a enviar dispositivos, puertas, grupos, personal y eventos a SmartGate. Se guarda únicamente su hash y no puede recuperarse después de generarlo.</p>
            <p>El personal se integra automáticamente al recibirlo: <code>personCode</code> se guarda como número de empleado, conservando ceros iniciales, y <code>complete_name</code> como nombre. Un registro existente con el mismo número conserva su departamento, su vínculo con HikCentral, su estado y sus asignaciones. Los demás recursos permanecen en la bandeja de integraciones.</p>
            <p><span class="badge">{{ $interfaceHTokenActive ? 'Token activo' : 'Sin token activo' }}</span></p>
            @if($generatedInterfaceHToken !== '')
                <div role="alert" class="alert success">
                    <strong>Copie y guarde este token ahora.</strong> Al salir de esta pantalla no podrá volver a verlo.
                    <code class="token-value">{{ $generatedInterfaceHToken }}</code>
                </div>
            @endif
            <div class="actions">
                @if(auth()->user()->can('interfaceh.generate') && (!$interfaceHTokenActive || auth()->user()->can('interfaceh.revoke')))<button wire:click="generateInterfaceHToken" wire:loading.attr="disabled" data-confirm="Generar un token nuevo revocará el token anterior. ¿Continuar?">
                    {{ $interfaceHTokenActive ? 'Rotar token' : 'Generar token' }}
                </button>@endif
                @if($interfaceHTokenActive && auth()->user()->can('interfaceh.revoke'))
                    <button class="danger" wire:click="revokeInterfaceHToken" wire:loading.attr="disabled" data-confirm="¿Revocar el token? interfazH perderá acceso hasta que configure uno nuevo.">Revocar token</button>
                @endif
            </div>
            <p class="muted small">Configure el token generado como token Bearer de la conexión SmartGate en interfazH. Use HTTPS y no lo incluya en el repositorio ni en tickets o bitácoras.</p>
            <p class="muted small">La API recibe lotes en <code>POST /api/devices</code>, <code>/api/doors</code>, <code>/api/groups</code>, <code>/api/personnel</code> y <code>/api/events</code>. La prueba de conexión es <code>POST /api/connection</code>.</p>
        </section>
    @elseif($section === 'summary')
        <div wire:poll.60s>
            <div class="stats summary-stats">
                <section class="card"><span>Entradas de personas hoy</span><strong>{{ $summary['events_today']['people']['entry'] }}</strong><a class="muted small" href="{{ route('people-events') }}">Ver eventos de personas</a></section>
                <section class="card"><span>Salidas de personas hoy</span><strong>{{ $summary['events_today']['people']['exit'] }}</strong><a class="muted small" href="{{ route('people-events') }}">Ver eventos de personas</a></section>
                <section class="card"><span>Entradas de vehículos hoy</span><strong>{{ $summary['events_today']['vehicles']['entry'] }}</strong><a class="muted small" href="{{ route('vehicle-events') }}">Ver eventos de vehículos</a></section>
                <section class="card"><span>Salidas de vehículos hoy</span><strong>{{ $summary['events_today']['vehicles']['exit'] }}</strong><a class="muted small" href="{{ route('vehicle-events') }}">Ver eventos de vehículos</a></section>
            </div>
            <section class="card">
                <h2>Pasos del día por empresa</h2>
                <p class="muted small">Pasos de hoy ({{ $summary['date'] }}, {{ \App\Support\Settings::timezone() }}) según la empresa del dispositivo, agrupados como en los eventos de personas y vehículos. Se excluyen accesos denegados y pasos sin sentido determinado. Se actualiza cada 60 segundos.</p>
                <p class="muted small">Las personas dentro son una estimación basada en las áreas y sus lectores configurados, incluidos los movimientos de días anteriores. No se cuentan ubicaciones desconocidas; las lecturas omitidas pueden afectar el resultado.</p>
                <div class="table-wrap"><table><thead><tr><th>Empresa</th><th>Nombre corto</th><th>Dispositivos</th><th>Personas dentro (estimadas)</th><th>Entradas personas</th><th>Salidas personas</th><th>Entradas vehículos</th><th>Salidas vehículos</th></tr></thead><tbody>
                    @forelse($summary['companies'] as $company)<tr wire:key="summary-company-{{ $loop->index }}"><td>{{ $company['name'] }}</td><td>{{ $company['short_name'] }}</td><td>{{ $company['devices'] }}</td><td>{{ $company['people_inside'] === null ? 'Sin configurar' : $company['people_inside'] }}</td><td><strong>{{ $company['events']['people']['entry'] }}</strong></td><td><strong>{{ $company['events']['people']['exit'] }}</strong></td><td><strong>{{ $company['events']['vehicles']['entry'] }}</strong></td><td><strong>{{ $company['events']['vehicles']['exit'] }}</strong></td></tr>
                    @empty<tr><td colspan="8" class="empty">Registre empresas en Administrativos › Empresas y asígnelas a los dispositivos.</td></tr>@endforelse
                </tbody></table></div>
            </section>
        </div>
    @elseif(in_array($section, ['movements', 'movements-people', 'movements-vehicles', 'people-events', 'vehicle-events']))
        @if($section === 'vehicle-events')
            <section class="card">
                <h2>Entradas y salidas con tag</h2>
                <p class="muted small">Últimos 20 pasos de vehículos. Las lecturas del mismo tag y vehículo en un acceso o pareja de lectores durante los 180 segundos siguientes a la primera cuentan como un paso. En una pareja, el primer lector indica el sentido. Se actualiza cada 30 segundos.</p>
                <livewire:recent-events-table :show-vehicles="true" />
            </section>
        @elseif($section === 'people-events')
            <section class="card">
                <h2>Entradas y salidas de personas</h2>
                <p class="muted small">Últimos 20 pasos de personas por tarjeta, rostro u otra credencial. Las lecturas cercanas del mismo tag en un acceso cuentan como un paso; el primer lector válido indica el sentido. Se actualiza cada 30 segundos.</p>
                <livewire:recent-events-table :show-vehicles="false" />
            </section>
        @endif
        @if(in_array($section, ['movements', 'movements-people', 'movements-vehicles']))
        <section class="card">
            <h2>{{ match($section) { 'movements-people' => 'Buscar recorrido de persona', 'movements-vehicles' => 'Buscar recorrido de vehículo', default => 'Seguimiento por persona, RFID y vehículo' } }}</h2>
            <form wire:submit="applyFilters">
                <div class="form-grid">
                    <x-input label="Desde" type="date" wire:model="from" required />
                    <x-input label="Hasta (inclusive)" type="date" wire:model="to" required />
                    @if($section !== 'movements-vehicles')
                        <x-select label="Persona" wire:model="person" :required="$section === 'movements-people'"><option value="">{{ $section === 'movements' ? 'Todas' : 'Seleccionar…' }}</option>@foreach($people as $item)<option value="{{ $item->id }}">{{ $item->employee_number }} · {{ $item->name }}</option>@endforeach</x-select>
                    @endif
                    @if($section !== 'movements-people')
                        <x-select label="Vehículo" wire:model="vehicle" :required="$section === 'movements-vehicles'"><option value="">{{ $section === 'movements' ? 'Todos' : 'Seleccionar…' }}</option>@foreach($vehicles as $item)<option value="{{ $item->id }}">{{ $item->plate }}</option>@endforeach</x-select>
                    @endif
                    <x-select label="Dispositivo" wire:model="device"><option value="">Todos</option>@foreach($devices as $item)<option value="{{ $item->id }}">{{ $item->name }}</option>@endforeach</x-select>
                    @if($section === 'movements')<x-input label="RFID exacto" wire:model="card" maxlength="32" />@endif
                </div>
                <div class="actions"><button>Consultar</button>@if($rows !== null) @can('reports.export')<a class="button secondary" href="{{ route('reports.movements', $appliedFilters) }}">Exportar CSV</a>@endcan @endif</div>
            </form>
            <p class="muted small">Se muestran eventos de acceso, incluidos intentos rechazados. El tipo mayor:menor es el código original, no una confirmación de paso físico. El sentido corresponde a la configuración del punto; un RFID no identificado no se atribuye al propietario actual.</p>
            @if($section !== 'movements')<p class="muted small">El recorrido incluye los movimientos históricos vinculados a la selección, aunque haya utilizado diferentes RFID. Solo se muestran puntos de acceso autorizados.</p>@endif
            @if($rows !== null)
            <div class="table-wrap"><table><thead><tr><th>Fecha</th><th>Persona</th><th>Vehículo</th><th>RFID</th><th>Equipo / ubicación</th><th>Sentido</th><th>Tipo</th><th>Fotografía</th></tr></thead><tbody>
                @forelse($rows as $row)<tr wire:key="movement-{{ $row->id }}"><td>{{ \App\Support\Settings::local($row->occurred_at) }}</td><td>{{ $row->person?->name ?? 'Sin identificar' }}<br><small>{{ $row->employee_number }}</small></td><td>{{ $row->vehicle?->plate ?? '—' }}</td><td>{{ $row->card_number ?? '—' }}</td><td>{{ $row->device->name }}<br><small>{{ $row->location }}@if($row->reader) · {{ $row->reader->label() }}@endif</small></td><td>{{ ['entry' => 'Entrada', 'exit' => 'Salida', 'unknown' => 'No determinado'][$row->direction] }}</td><td>{{ \App\Support\HikCentralEventTypes::label($row->event_type) ?? $row->event_type }}@if(\App\Support\HikCentralEventTypes::label($row->event_type))<br><small>{{ $row->event_type }}</small>@endif</td><td><x-event-photos :movement="$row" /></td></tr>
                @empty<tr><td colspan="8" class="empty">No hay movimientos para los filtros seleccionados.</td></tr>@endforelse
            </tbody></table></div>{{ $rows->links() }}
            @else
                <p class="muted">Seleccione {{ $section === 'movements-people' ? 'una persona' : 'un vehículo' }} y pulse Consultar.</p>
            @endif
        </section>
        @endif
    @elseif($isAudit)
        <section class="card">
            <h2>Bitácora de operaciones</h2>
            <p class="muted">
                @switch($section)
                    @case('audit')
                        Incluye autenticaciones, cambios, solicitudes, confirmaciones y fallos.
                        @break
                    @case('audit-logins')
                        Inicios y cierres de sesión, e intentos de acceso fallidos.
                        @break
                    @case('audit-roles')
                        Cambios registrados en roles y en las asignaciones de roles a usuarios.
                        @break
                    @default
                        Altas, bajas y cambios registrados para este catálogo.
                @endswitch
                La bitácora es de solo lectura desde la aplicación.
            </p>
            <div class="table-wrap"><table><thead><tr><th>Fecha</th><th>Actor</th><th>Acción</th><th>Entidad</th><th>Detalle</th></tr></thead><tbody>
                @forelse($rows as $row)
                    @php($action = \App\Support\AuditLog::label($row, $section))
                    <tr wire:key="audit-{{ $row->id }}">
                        <td>{{ \App\Support\Settings::local($row->created_at) }}</td>
                        <td>{{ $row->causer?->name ?? 'Sistema / no autenticado' }}@if($row->description === 'auth.failed' && $row->getProperty('email'))<br><small>{{ $row->getProperty('email') }}</small>@endif</td>
                        <td>{{ $action }}@if($action !== $row->description)<br><small>{{ $row->description }}</small>@endif</td>
                        <td>{{ $row->subject_type ? class_basename($row->subject_type).' #'.$row->subject_id : '—' }}</td>
                        <td><details><summary>Ver detalle</summary><pre>{{ json_encode($row->properties, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}</pre></details></td>
                    </tr>
                @empty<tr><td colspan="5" class="empty">Sin registros en esta sección.</td></tr>@endforelse
            </tbody></table></div>{{ $rows->links() }}
            @if($section === 'audit')
                <p class="muted small">Un administrador de base de datos sí puede alterar la bitácora: para evidencia inmutable configure un destino externo de solo anexado.</p>
            @endif
        </section>
    @elseif($section === 'users' && $showRoleEditor)
        <form wire:submit="saveRole" wire:key="role-editor-{{ $editingRoleId ?? 'new' }}" wire:keydown.escape.window="closeRoleEditor" x-data x-init="window.scrollTo(0, 0)">
            <section class="card">
                <div class="toolbar">
                    <div>
                        <h2>{{ $editingRoleId ? 'Permisos y empresas: '.$roles->firstWhere('id', $editingRoleId)?->name : 'Nuevo rol' }}</h2>
                        <p class="muted small">Cada acción permite consultar su módulo. La configuración de HikCentral requiere tanto «Configurar HikCentral» como «Autorizar configuración de HikCentral».</p>
                    </div>
                    <button type="button" class="secondary" wire:click="closeRoleEditor">← Volver a usuarios y roles</button>
                </div>
                @if(!$editingRoleId)
                    <div class="form-grid">
                        <x-input label="Nombre del rol" wire:model="roleName" required maxlength="50" />
                    </div>
                    @error('roleName')<div role="alert" class="alert error">{{ $message }}</div>@enderror
                @endif
                <h3>Permisos por módulo</h3>
                <div class="permission-grid">
                    @foreach($permissions->groupBy(fn ($permission) => explode('.', $permission->name)[0]) as $module => $modulePermissions)
                        <fieldset><legend>{{ \App\Support\Permissions::moduleLabel($module) }}</legend>
                            @foreach($modulePermissions->sortBy(fn ($permission) => str_ends_with($permission->name, '.view') ? 0 : 1) as $permission)
                                <label class="check"><input type="checkbox" wire:model="rolePermissions" value="{{ $permission->name }}"> {{ \App\Support\Permissions::label($permission->name) }}</label>
                            @endforeach
                        </fieldset>
                    @endforeach
                </div>
            </section>
            <section class="card">
                <h3>Empresas visibles</h3>
                <p class="muted small">Si no se selecciona ninguna empresa, el rol no verá datos de empresas. El administrador siempre conserva acceso total.</p>
                <div class="permission-grid">
                    @forelse($roleCompanies as $company)
                        <label class="check"><input type="checkbox" wire:model="roleCompanyIds" value="{{ $company->id }}"> {{ $company->name }}</label>
                    @empty
                        <p class="muted">No hay empresas registradas.</p>
                    @endforelse
                </div>
            </section>
            <div class="save-bar">
                <button wire:loading.attr="disabled">{{ $editingRoleId ? 'Guardar permisos y empresas' : 'Crear rol' }}</button>
                <button type="button" class="secondary" wire:click="closeRoleEditor">Cancelar</button>
            </div>
        </form>
    @elseif($section === 'users')
        @if(($editingId && auth()->user()->can('users.edit')) || (!$editingId && auth()->user()->can('users.create')))
        <section class="card">
            <h2>{{ $editingId ? 'Editar usuario y rol' : 'Crear usuario' }}</h2>
            <form wire:submit="saveUser">
                <div class="form-grid">
                    <x-input label="Nombre" wire:model="name" required />
                    <x-input label="Correo" wire:model="email" type="email" required autocomplete="off" />
                    <x-input :label="$editingId ? 'Nueva contraseña (opcional)' : 'Contraseña (mínimo 12 caracteres)'" wire:model="password" type="password" autocomplete="new-password" />
                    <x-select label="Rol" wire:model="role">@foreach($roles as $item)<option value="{{ $item->name }}">{{ $item->name }}</option>@endforeach</x-select>
                </div>
                <div class="actions"><button>Guardar usuario</button><button type="button" class="secondary" wire:click="resetForm">Limpiar</button></div>
            </form>
        </section>
        @endif
        @can('users.view')
        <section class="card">
            <div class="table-wrap"><table><thead><tr><th>Nombre</th><th>Correo</th><th>Roles</th><th></th></tr></thead><tbody>
                @foreach($rows as $row)<tr wire:key="user-{{ $row->id }}"><td>{{ $row->name }}</td><td>{{ $row->email }}</td><td>{{ $row->getRoleNames()->join(', ') }}</td><td>@can('users.edit')<button class="secondary" wire:click="editUser({{ $row->id }})">Editar</button>@endcan</td></tr>@endforeach
            </tbody></table></div>{{ $rows->links() }}
        </section>
        @endcan
        @can('roles.view')
        <section class="card">
            <div class="toolbar">
                <h3>Permisos y empresas por rol</h3>
                @if(auth()->user()->hasRole('Administrador') && auth()->user()->can('roles.edit'))<button type="button" wire:click="createRole">+ Nuevo rol</button>@endif
            </div>
            <div class="table-wrap"><table><thead><tr><th>Rol</th><th>Permisos</th><th>Empresas con acceso</th><th></th></tr></thead><tbody>
                @foreach($roles as $item)
                    @php($assignedCompanies = $roleCompanyNames->get($item->id, collect()))
                    <tr wire:key="role-{{ $item->id }}">
                        <td>{{ $item->name }}</td>
                        <td>{{ $item->name === 'Administrador' ? 'Acceso total' : $item->permissions->pluck('name')->join(' · ') }}</td>
                        <td>{{ $item->name === 'Administrador' ? 'Todas las empresas' : ($assignedCompanies->isEmpty() ? 'Ninguna (sin datos de empresas)' : $assignedCompanies->pluck('name')->join(', ')) }}</td>
                        <td>@if($item->name !== 'Administrador' && auth()->user()->hasRole('Administrador') && auth()->user()->can('roles.edit'))<button class="secondary" wire:click="editRole({{ $item->id }})">Editar permisos y empresas</button>@endif</td>
                    </tr>
                @endforeach
            </tbody></table></div>
        </section>
        @endcan
    @elseif($section === 'backups')
        <section class="card">
            <div class="toolbar">
                <div class="backup-intro">
                    <h2>Respaldo del sistema</h2>
                    <p class="muted">Base de datos y archivos privados. Automático todos los días a las 02:00 ({{ \App\Support\Settings::timezone() }}); limpieza a las 03:00 y monitoreo a las 04:00.</p>
                </div>
                @can('backups.create')<button wire:click="backup" wire:loading.attr="disabled">Solicitar respaldo</button>@endcan
            </div>
            @can('backups.upload')
            <form class="backup-upload" method="post" action="{{ route('backups.upload') }}" enctype="multipart/form-data">
                @csrf
                <label class="field">
                    <span>Subir respaldo ZIP (máximo 1 GiB)</span>
                    <input type="file" name="backup_file" accept=".zip,application/zip" required />
                </label>
                <button class="secondary">Subir y validar</button>
            </form>
            @endcan
            <details class="small muted">
                <summary>Requisitos y recomendaciones</summary>
                <p>Requiere mysqldump y un worker de colas activo. BACKUP_ARCHIVE_PASSWORD es opcional; sin ella el ZIP queda sin cifrar. Conserve APP_KEY y, si se configura, la contraseña del respaldo fuera del servidor. El servidor también debe permitir el tamaño de carga. Configure notificaciones y una copia externa antes de producción.</p>
            </details>
        </section>

        <section class="card" x-data="{ restore: null }" @keydown.escape.window="restore = null">
            <h2>Respaldos disponibles</h2>
            <div class="table-wrap">
                <table class="backup-table">
                    <thead>
                        <tr>
                            <th>Nombre</th>
                            @can('backups.download')<th>Descargar</th>@endcan
                            @can('backups.restore')<th>Restaurar</th>@endcan
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($backups as $file)
                            @php($filename = basename($file))
                            @php($disk = \Illuminate\Support\Facades\Storage::disk('backups'))
                            <tr wire:key="backup-{{ $filename }}">
                                <td>
                                    <strong>{{ $filename }}</strong><br>
                                    <small>{{ \App\Support\Settings::local(\Carbon\CarbonImmutable::createFromTimestampUTC($disk->lastModified($file))) }} · {{ \Illuminate\Support\Number::fileSize($disk->size($file), precision: 1) }}</small>
                                </td>
                                @can('backups.download')
                                <td><a class="button secondary" href="{{ route('backups.download', ['backup' => $filename]) }}">Descargar</a></td>
                                @endcan
                                @can('backups.restore')
                                <td><button type="button" class="danger" data-name="{{ $filename }}" data-url="{{ route('backups.restore', ['backup' => $filename]) }}" @click="restore = { ...$el.dataset }">Restaurar</button></td>
                                @endcan
                            </tr>
                        @empty
                            <tr><td colspan="3" class="empty">Aún no hay respaldos completados.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            @can('backups.restore')
            <div wire:ignore>
                <template x-if="restore">
                    <div class="modal-backdrop" @click.self="restore = null">
                        <div class="modal" role="dialog" aria-modal="true" aria-labelledby="restore-title">
                            <div class="modal-header">
                                <h2 id="restore-title">Restaurar respaldo</h2>
                                <button type="button" class="modal-close" aria-label="Cerrar" @click="restore = null">×</button>
                            </div>
                            <p class="backup-name"><strong x-text="restore.name"></strong></p>
                            <p class="alert error">La restauración reemplaza la base de datos y los archivos privados. Antes de hacerlo se genera un respaldo de seguridad. Tras restaurar, puede ser necesario volver a iniciar sesión.</p>
                            <form method="post" :action="restore.url">
                                @csrf
                                <label class="field">
                                    <span>Para confirmar, escribe RESTAURAR</span>
                                    <input name="confirmation" required pattern="RESTAURAR" autocomplete="off" x-init="$nextTick(() => $el.focus())" />
                                </label>
                                <div class="actions">
                                    <button class="danger">Restaurar</button>
                                    <button type="button" class="secondary" @click="restore = null">Cancelar</button>
                                </div>
                            </form>
                        </div>
                    </div>
                </template>
            </div>
            @endcan
        </section>

        <section class="card">
            <h2>Actividad reciente</h2>
            <div class="table-wrap">
                <table>
                    <thead><tr><th>Evento</th><th>Fecha</th></tr></thead>
                    <tbody>
                        @forelse($backupActivity as $event)
                            <tr>
                                <td>{{ match($event->description) {
                                    'backup.requested' => 'Respaldo solicitado',
                                    'backup.completed' => 'Respaldo completado',
                                    'backup.failed' => 'Respaldo fallido',
                                    'backup.downloaded' => 'Respaldo descargado',
                                    'backup.uploaded' => 'Respaldo subido',
                                    'backup.restore.requested' => 'Restauración solicitada',
                                    'backup.restore.completed' => 'Restauración completada',
                                    'backup.restore.failed' => 'Restauración fallida',
                                    default => $event->description,
                                } }}</td>
                                <td>{{ \App\Support\Settings::local($event->created_at) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="2" class="empty">Aún no hay actividad de respaldos.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    @elseif($section === 'smtp')
        <section class="card">
            <h2>Servidor de correo saliente</h2>
            <p class="muted">Se usa para las notificaciones del sistema. Mientras no se configure, los correos se escriben en el log.</p>
            <form wire:submit="saveSmtp">
                <fieldset @disabled(!auth()->user()->can('smtp.edit'))>
                <div class="form-grid">
                    <x-input label="Servidor SMTP" wire:model="smtpHost" required maxlength="255" placeholder="smtp.ejemplo.com" />
                    <x-input label="Puerto" wire:model="smtpPort" type="number" min="1" max="65535" required />
                    <x-select label="Seguridad" wire:model="smtpScheme"><option value="smtp">STARTTLS / sin cifrado (587, 25)</option><option value="smtps">SSL/TLS implícito (465)</option></x-select>
                    <x-input label="Usuario (vacío = sin autenticación)" wire:model="smtpUsername" autocomplete="off" maxlength="255" />
                    <x-input :label="$smtpPasswordSet ? 'Contraseña (vacía = sin cambios)' : 'Contraseña'" wire:model="smtpPassword" type="password" autocomplete="new-password" maxlength="255" />
                    <x-input label="Correo remitente" wire:model="smtpFromAddress" type="email" required maxlength="255" />
                    <x-input label="Nombre remitente" wire:model="smtpFromName" required maxlength="255" />
                </div>
                @can('smtp.edit')<div class="actions"><button wire:loading.attr="disabled">Guardar</button></div>@endcan
                </fieldset>
            </form>
        </section>
        @can('smtp.test')
        <section class="card">
            <h2>Enviar correo de prueba</h2>
            <form wire:submit="sendTestMail">
                <div class="form-grid"><x-input label="Destinatario" wire:model="smtpTestTo" type="email" required maxlength="255" /></div>
                <div class="actions"><button wire:loading.attr="disabled">Enviar prueba</button></div>
            </form>
        </section>
        @endcan
    @elseif($section === 'timezone')
        <section class="card">
            <h2>Zona horaria del sistema</h2>
            <p class="muted">Los registros se guardan siempre en UTC. Esta zona se usa para mostrar fechas, filtrar movimientos por día, exportar reportes y programar tareas como los respaldos.</p>
            <form wire:submit="saveTimezone">
                <fieldset @disabled(!auth()->user()->can('timezone.edit'))>
                <div class="form-grid">
                    <x-select label="Zona horaria" wire:model="timezone">@foreach($timezones as $zone)<option value="{{ $zone }}">{{ $zone }}</option>@endforeach</x-select>
                </div>
                <p>Hora actual en esta zona: <strong>{{ \App\Support\Settings::local(now()) }}</strong></p>
                @can('timezone.edit')<div class="actions"><button wire:loading.attr="disabled">Guardar</button></div>@endcan
                </fieldset>
            </form>
        </section>
    @endif
</div>
