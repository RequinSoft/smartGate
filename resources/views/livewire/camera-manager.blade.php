<div>
    @if($status !== '')<div role="status" class="alert success">{{ $status }}</div>@endif

    @if($canSubscribe)
        <section class="card">
            <h2>Avisos en tiempo real de HikCentral</h2>
            <p class="muted">Para fotografiar en el momento, HikCentral debe avisar a SmartGate cuando pasa una tarjeta. Indique la dirección con la que el servidor de HikCentral llega a SmartGate (no use <code>localhost</code>).</p>
            <form wire:submit="subscribe">
                <x-input label="Dirección de SmartGate vista desde HikCentral" type="url" wire:model="eventUrl" placeholder="https://10.0.0.10" />
                @error('eventUrl')<div role="alert" class="alert error">{{ $message }}</div>@enderror
                <div class="actions"><button wire:loading.attr="disabled">Activar avisos en HikCentral</button></div>
            </form>
            <p class="muted small">
                @if($notification)
                    Último aviso recibido: {{ \App\Support\Settings::local($notification['received_at']) }}, {{ $notification['delay'] }} s después de la lectura.@if(abs($notification['delay']) > \App\Services\EventSnapshots::MAX_DELAY_SECONDS) <strong>Llegó demasiado tarde para tomar fotografía; revise la hora de los equipos.</strong>@endif
                @else
                    Aún no se ha recibido ningún aviso.
                @endif
            </p>
        </section>
    @endif

    <section class="card">
        <div class="toolbar">
            <h2>Cámaras registradas</h2>
            @if(!$showForm)@can('cameras.create')<button type="button" wire:click="create" wire:loading.attr="disabled">+ Añadir cámara</button>@endcan @endif
        </div>
        @if($showForm)
            <form wire:submit="save">
                @if($errors->any())<div role="alert" class="alert error"><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
                <div class="form-grid">
                    <x-input label="Nombre" wire:model="name" required />
                    <x-select label="Marca" wire:model="brand">@foreach(\App\Models\Camera::BRANDS as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach</x-select>
                    <x-input label="Dirección (http://ip:puerto)" type="url" wire:model="baseUrl" required />
                    <x-input label="Canal" type="number" min="1" max="64" wire:model="channel" required />
                    <x-input label="Usuario" wire:model="username" autocomplete="off" required />
                    <x-input :label="$editingId ? 'Contraseña (vacía = sin cambios)' : 'Contraseña'" type="password" wire:model="password" autocomplete="new-password" />
                </div>
                <fieldset>
                    <legend>Puertas que fotografía</legend>
                    @forelse($doorOptions as $code => $door)
                        <label class="check" wire:key="door-{{ $code }}"><input type="checkbox" wire:model="doors" value="{{ $code }}">{{ $door['label'] }}</label>
                    @empty
                        <p class="muted">No hay puertas. Agregue primero el equipo en Dispositivos.</p>
                    @endforelse
                </fieldset>
                <div class="actions"><button wire:loading.attr="disabled">Guardar</button><button type="button" class="secondary" wire:click="resetForm">Cancelar</button></div>
            </form>
        @endif
        <div class="table-wrap"><table><thead><tr><th>Cámara</th><th>Dirección</th><th>Puertas</th><th>Estado</th><th>Última foto</th><th></th></tr></thead><tbody>
            @forelse($cameras as $camera)
                <tr wire:key="camera-{{ $camera->id }}">
                    <td>{{ $camera->name }}<br><small>{{ \App\Models\Camera::BRANDS[$camera->brand] ?? $camera->brand }} · canal {{ $camera->channel }}</small></td>
                    <td>{{ $camera->base_url }}</td>
                    <td>@forelse($camera->doors as $door){{ $door->device?->name }} · {{ $door->door_name ?? 'Puerta '.$door->door_index_code }}<br>@empty Sin puerta @endforelse</td>
                    <td><span class="badge">{{ $camera->active ? 'Activa' : 'Inactiva' }}</span></td>
                    <td>{{ $camera->last_capture_at ? \App\Support\Settings::local($camera->last_capture_at) : '—' }}@if($camera->last_error)<br><small>{{ $camera->last_error }}</small>@endif</td>
                    <td><div class="actions">
                        <a class="button secondary" href="{{ route('cameras.preview', $camera->id) }}" target="_blank" rel="noopener">Probar</a>
                        @can('cameras.edit')<button type="button" class="secondary" wire:click="edit({{ $camera->id }})">Editar</button>@endcan
                        @if($camera->active && auth()->user()->can('cameras.deactivate'))<button type="button" class="secondary" wire:click="setActive({{ $camera->id }}, false)">Desactivar</button>@elseif(!$camera->active && auth()->user()->can('cameras.reactivate'))<button type="button" class="secondary" wire:click="setActive({{ $camera->id }}, true)">Reactivar</button>@endif
                        @can('cameras.delete')<button type="button" class="danger" wire:click="delete({{ $camera->id }})" data-confirm="¿Eliminar esta cámara? Las fotografías ya tomadas se conservan." wire:loading.attr="disabled">Eliminar</button>@endcan
                    </div></td>
                </tr>
            @empty
                <tr><td colspan="6" class="empty">No hay cámaras registradas.</td></tr>
            @endforelse
        </tbody></table></div>
    </section>
</div>
