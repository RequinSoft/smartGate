<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>SmartGate · Trazabilidad de acceso</title>
    <link rel="icon" href="{{ asset('favicon.ico') }}" sizes="any">
    <x-theme-script />
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @livewireStyles
</head>
<body>
    <header class="topbar">
        <a href="{{ route(auth()->check() ? (\App\Livewire\Workspace::homeSectionFor(auth()->user()) ?? 'vehicle-events') : 'vehicle-events') }}" class="brand">Smart<span>Gate</span></a>
        <span class="muted">Control de acceso · Trazabilidad RFID</span>
        <div class="theme-switch" role="group" aria-label="Tema de la interfaz">
            <button type="button" data-theme-choice="auto" title="Día de 07:00 a 19:00, noche el resto">Auto</button>
            <button type="button" data-theme-choice="day">Día</button>
            <button type="button" data-theme-choice="night">Noche</button>
        </div>
        @auth
            <div class="account">{{ auth()->user()->isHiddenFromInterface() ? 'Administración' : auth()->user()->name }}
                <form method="POST" action="{{ route('logout') }}">@csrf<button class="secondary">Salir</button></form>
            </div>
        @endauth
    </header>
    <div class="shell">
        @if(auth()->check() && !auth()->user()->must_change_password)
            <nav aria-label="Menú principal">
                @foreach(\App\Livewire\Workspace::menuGroupsFor(auth()->user()) as $group => $sections)
                    @php($activeGroup = collect($sections)->contains(fn ($key) => request()->routeIs($key)))
                    <details class="nav-group" @if($activeGroup) open @endif>
                        <summary class="nav-title">
                            <span>{{ $group }}</span>
                            <svg class="nav-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m9 18 6-6-6-6"/></svg>
                        </summary>
                        <div class="nav-links">
                            @php($submenus = [
                                'vehicles' => ['vehicles' => 'Todos los vehículos', 'personal-vehicles' => 'Personales', 'company-vehicles' => 'De la empresa'],
                                'rfid-tags' => ['rfid-tags' => 'Todos los RFID', 'rfid-tags-people' => 'Personas', 'rfid-tags-vehicles' => 'Vehículos', 'rfid-tags-unassigned' => 'Sin asignar'],
                                'movements' => ['movements' => 'Todos los movimientos', 'movements-people' => 'Buscar personas', 'movements-vehicles' => 'Buscar vehículos'],
                            ])
                            @foreach($sections as $key)
                                @if(in_array($key, ['personal-vehicles', 'company-vehicles', 'rfid-tags-people', 'rfid-tags-vehicles', 'rfid-tags-unassigned', 'movements-people', 'movements-vehicles'], true))
                                    @continue
                                @endif
                                @if(isset($submenus[$key]))
                                    <details class="nav-submenu" @if(request()->routeIs(...array_keys($submenus[$key]))) open @endif>
                                        <summary>
                                            <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="{{ \App\Livewire\Workspace::MENU_ICONS[$key] }}"/></svg>
                                            <span>{{ \App\Livewire\Workspace::SECTIONS[$key][0] }}</span>
                                            <svg class="nav-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m9 18 6-6-6-6"/></svg>
                                        </summary>
                                        <div class="nav-submenu-links">
                                            @foreach($submenus[$key] as $childKey => $label)
                                                @if(in_array($childKey, $sections, true))
                                                    <a href="{{ route($childKey) }}" @class(['selected' => request()->routeIs($childKey)]) @if(request()->routeIs($childKey)) aria-current="page" @endif>{{ $label }}</a>
                                                @endif
                                            @endforeach
                                        </div>
                                    </details>
                                    @continue
                                @endif
                                <a href="{{ route($key) }}" @if(in_array($key, ['summary', 'people-events', 'vehicle-events'], true)) wire:navigate @endif @class(['selected' => request()->routeIs($key)]) @if(request()->routeIs($key)) aria-current="page" @endif>
                                    <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="{{ \App\Livewire\Workspace::MENU_ICONS[\Illuminate\Support\Str::after($key, 'audit-')] ?? \App\Livewire\Workspace::MENU_ICONS['audit'] }}"/></svg>
                                    <span>{{ \App\Livewire\Workspace::SECTIONS[$key][0] }}</span>
                                </a>
                            @endforeach
                        </div>
                    </details>
                @endforeach
                <div class="nav-clock" data-server-clock data-now="{{ now()->getTimestampMs() }}" data-timezone="{{ \App\Support\Settings::timezone() }}">
                    <span>Hora del servidor</span>
                    <time data-clock-time>{{ \App\Support\Settings::local(now(), 'H:i:s') }}</time>
                    <small data-clock-date>{{ \App\Support\Settings::local(now(), 'Y-m-d') }}</small>
                    <small>{{ \App\Support\Settings::timezone() }}</small>
                </div>
                <p class="nav-note">Operaciones auditadas.</p>
            </nav>
        @endif
        <main>{{ $slot }}</main>
    </div>
    @livewireScripts
</body>
</html>
