<div class="table-wrap" wire:poll.30s>
    <table>
        <thead><tr><th>Fecha y hora</th><th>{{ $showVehicles ? 'Vehículo' : 'Persona' }}</th><th>{{ $showVehicles ? 'Tag' : 'Credencial' }}</th><th>Movimiento</th><th>Punto de acceso</th><th>Fotografía</th><th>Historial</th></tr></thead>
        <tbody>
            @forelse($recentPassages as ['movement' => $movement, 'label' => $passage])
                <tr wire:key="recent-event-{{ $movement->id }}">
                    <td>{{ \App\Support\Settings::local($movement->occurred_at, 'Y-m-d') }}<br><strong>{{ \App\Support\Settings::local($movement->occurred_at, 'H:i:s') }}</strong></td>
                    @if($showVehicles)
                        @php($responsibles = $movement->vehicle->assignments->pluck('person.name')->filter(fn ($name) => $name !== null)->uniqueStrict()->implode(', '))
                        @php($vehicleDetail = match ($movement->vehicle->ownership) {
                            'company' => filled($movement->vehicle->economic_number) ? 'Número económico: '.$movement->vehicle->economic_number : '',
                            'personal' => $responsibles !== '' ? 'Persona: '.$responsibles : '',
                            default => '',
                        })
                        <td><strong>{{ \App\Models\Vehicle::OWNERSHIP_TYPES[$movement->vehicle->ownership] ?? 'Sin clasificar' }}</strong><br><small>{{ collect([$movement->vehicle->brand, $movement->vehicle->model, $movement->vehicle->color])->filter()->implode(' · ') ?: $movement->vehicle->description }}</small><br><small>Placa: {{ $movement->vehicle->plate }}</small><br><small>{{ $vehicleDetail }}</small></td>
                    @else
                        <td><strong>{{ $movement->person->name }}</strong><br><small>{{ $movement->person->employee_number }}{{ $movement->person->department ? ' · '.$movement->person->department : '' }}</small>@if($movement->vehicle)<br><small>{{ $movement->vehicle->plate }}</small>@endif</td>
                    @endif
                    <td>{{ $movement->card_number ?? ($showVehicles ? '—' : 'Sin tarjeta') }}</td>
                    <td><span @class(['badge', 'badge-entry' => in_array($passage, ['Entró', 'Entrada']), 'badge-exit' => in_array($passage, ['Salió', 'Salida']), 'badge-denied' => str_contains($passage, 'denegad')])>{{ $passage }}</span>@if(blank($movement->card_number) && ($label = \App\Support\HikCentralEventTypes::label($movement->event_type)))<br><small>{{ $label }}</small>@endif</td>
                    <td>{{ $movement->device->name }}<br><small>{{ filled($movement->card_number) && $passage === 'Sentido no determinado' ? ($movement->reader?->door_name ?: $movement->location) : ($movement->reader?->label() ?? $movement->location) }}</small></td>
                    <td><x-event-photos :movement="$movement" /></td>
                    <td>@if(filled($movement->card_number))<button type="button" class="secondary" wire:click="showReadings({{ $movement->id }})" aria-label="Ver lecturas del tag {{ $movement->card_number }}">Ver lecturas</button>@else—@endif</td>
                </tr>
            @empty
                <tr><td colspan="7" class="empty">{{ $showVehicles ? 'Aún no hay movimientos de vehículos.' : 'Aún no hay movimientos de personas.' }}</td></tr>
            @endforelse
        </tbody>
    </table>
    @if($readings !== null)
        @teleport('body')
            <div class="modal-backdrop" wire:click.self="closeReadings" wire:keydown.escape.window="closeReadings">
                <div class="modal" role="dialog" aria-modal="true" aria-labelledby="tag-readings-title">
                    <div class="modal-header">
                        <h2 id="tag-readings-title">Lecturas de este paso · tag {{ $historyMovement->card_number }}</h2>
                        <button type="button" class="modal-close" wire:click="closeReadings" aria-label="Cerrar">&times;</button>
                    </div>
                    <p class="muted small">{{ $showVehicles ? 'Lecturas del mismo tag y vehículo en el mismo acceso o pareja de lectores durante los 180 segundos contados desde la primera lectura.' : 'Lecturas del mismo tag, persona y acceso dentro de la secuencia que se resumió como un solo paso.' }}</p>
                    <div class="table-wrap">
                        <table>
                            <thead><tr><th>Fecha y hora</th><th>Punto de acceso</th><th>Lectura</th><th>Fotografía</th></tr></thead>
                            <tbody>
                                @forelse($readings as $reading)
                                    <tr wire:key="tag-reading-{{ $reading->id }}">
                                        <td>{{ \App\Support\Settings::local($reading->occurred_at) }}</td>
                                        <td>{{ $reading->device->name }}<br><small>{{ $reading->reader?->label() ?? $reading->location }}</small></td>
                                        <td>{{ $reading->passage() }}<br><small>{{ \App\Support\HikCentralEventTypes::label($reading->event_type) ?? $reading->event_type }}</small></td>
                                        <td><x-event-photos :movement="$reading" /></td>
                                    </tr>
                                @empty
                                    <tr><td colspan="4" class="empty">No hay lecturas para este tag.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        @endteleport
    @endif
</div>
