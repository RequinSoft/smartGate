<?php

namespace App\Livewire;

use App\Http\Controllers\HikCentralEventController;
use App\Models\Camera;
use App\Models\Device;
use App\Models\DeviceReader;
use App\Models\HikCentralDevice;
use App\Services\EventSnapshots;
use App\Services\HikCentralClient;
use App\Support\Audit;
use App\Support\CompanyAccess;
use App\Support\HikCentralEventTypes;
use App\Support\Settings;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Throwable;

class CameraManager extends Component
{
    private const URL_SETTING = 'hikcentral_event_url';

    public ?int $editingId = null;

    public bool $showForm = false;

    public string $name = '';

    public string $brand = 'hikvision';

    public string $baseUrl = '';

    public int|string $channel = 1;

    public string $username = '';

    public string $password = '';

    public array $doors = [];

    #[Locked]
    public array $doorOptions = [];

    public string $eventUrl = '';

    public string $status = '';

    public function mount(): void
    {
        Gate::authorize('cameras.view');
        $this->eventUrl = Settings::get(self::URL_SETTING) ?? rtrim(url('/'), '/');
    }

    public function create(): void
    {
        Gate::authorize('cameras.create');
        $this->resetForm();
        $this->doorOptions = $this->loadDoors();
        $this->showForm = true;
    }

    public function edit(int $id): void
    {
        Gate::authorize('cameras.edit');
        $this->resetForm();
        $camera = $this->camera($id);
        $this->editingId = $camera->id;
        $this->name = $camera->name;
        $this->brand = $camera->brand;
        $this->baseUrl = $camera->base_url;
        $this->channel = $camera->channel;
        $this->username = $camera->username;
        $this->doorOptions = $this->loadDoors();
        foreach ($camera->doors as $door) {
            $this->doorOptions[$door->door_index_code] ??= ['device_id' => $door->device_id, 'door_name' => $door->door_name, 'label' => $door->door_name ?? 'Puerta '.$door->door_index_code];
            $this->doors[] = (string) $door->door_index_code;
        }
        $this->showForm = true;
    }

    public function resetForm(): void
    {
        $this->reset('editingId', 'showForm', 'name', 'brand', 'baseUrl', 'channel', 'username', 'password', 'doors', 'doorOptions', 'status');
        $this->resetValidation();
    }

    public function save(): void
    {
        Gate::authorize($this->editingId === null ? 'cameras.create' : 'cameras.edit');
        $camera = $this->editingId === null ? null : $this->camera($this->editingId);
        $this->baseUrl = rtrim(trim($this->baseUrl), '/');
        $needsPassword = $camera === null || $camera->base_url !== $this->baseUrl;
        $this->validate([
            'name' => 'required|string|max:255',
            'brand' => ['required', Rule::in(array_keys(Camera::BRANDS))],
            'baseUrl' => 'required|url:http,https|max:255',
            'channel' => 'required|integer|between:1,64',
            'username' => 'required|string|max:255',
            'password' => ($needsPassword ? 'required' : 'nullable').'|string|max:255',
            'doors' => 'required|array|min:1',
            'doors.*' => ['required', Rule::in(array_map('strval', array_keys($this->doorOptions)))],
        ], attributes: ['name' => 'nombre', 'baseUrl' => 'dirección', 'channel' => 'canal', 'username' => 'usuario', 'password' => 'contraseña', 'doors' => 'puertas']);
        $parts = parse_url($this->baseUrl);
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment']) || ! in_array($parts['path'] ?? '', ['', '/'], true)) {
            $this->addError('baseUrl', 'Use solamente esquema, host y puerto, sin credenciales ni ruta.');

            return;
        }
        DB::transaction(function () use ($camera): void {
            $camera ??= new Camera(['active' => true]);
            $camera->fill([
                'name' => $this->name, 'brand' => $this->brand, 'base_url' => $this->baseUrl,
                'channel' => (int) $this->channel, 'username' => $this->username,
            ]);
            if ($this->password !== '') {
                $camera->password = $this->password;
            }
            $camera->save();
            $camera->doors()->delete();
            foreach (array_unique($this->doors) as $code) {
                $camera->doors()->create([
                    'door_index_code' => (string) $code,
                    'device_id' => $this->doorOptions[$code]['device_id'],
                    'door_name' => $this->doorOptions[$code]['door_name'],
                ]);
            }
            Audit::record('camera.doors.updated', $camera, ['doors' => array_values($this->doors)]);
        });
        $this->resetForm();
        $this->status = 'Cámara guardada. Use «Probar» para comprobar la imagen.';
    }

    public function setActive(int $id, bool $active): void
    {
        Gate::authorize($active ? 'cameras.reactivate' : 'cameras.deactivate');
        $this->camera($id)->update(['active' => $active]);
        $this->status = $active ? 'Cámara activada.' : 'Cámara desactivada.';
    }

    public function delete(int $id): void
    {
        Gate::authorize('cameras.delete');
        $this->camera($id)->delete();
        $this->resetForm();
        $this->status = 'Cámara eliminada. Las fotografías ya tomadas se conservan.';
    }

    /** Asks HikCentral to notify SmartGate of the selected event types as they happen. */
    public function subscribe(HikCentralClient $client): void
    {
        $this->authorizeSubscription();
        $this->eventUrl = rtrim(trim($this->eventUrl), '/');
        $this->validate(['eventUrl' => 'required|url:http,https|max:255'], attributes: ['eventUrl' => 'dirección de SmartGate']);
        $types = HikCentralEventTypes::selected();
        if ($types === []) {
            $this->addError('eventUrl', 'Seleccione al menos un tipo de evento en Configuración > HikCentral.');

            return;
        }
        $stored = Settings::get(HikCentralEventController::TOKEN_SETTING);
        $token = $stored ? Crypt::decryptString($stored) : Str::random(48);
        Settings::put([self::URL_SETTING => $this->eventUrl, HikCentralEventController::TOKEN_SETTING => $stored ?? Crypt::encryptString($token)]);
        try {
            $client->command(config('hikvision.hikcentral.event_subscribe_path'), [
                'eventTypes' => array_values($types),
                'eventDest' => $this->eventUrl.'/api/hikcentral/events/'.$token,
            ]);
        } catch (Throwable $exception) {
            report($exception);
            $this->addError('eventUrl', 'HikCentral no aceptó la suscripción: '.$exception->getMessage());

            return;
        }
        Audit::record('hikcentral.events.subscribed', properties: ['url' => $this->eventUrl, 'types' => array_values($types)]);
        $this->status = 'HikCentral aceptó los avisos en tiempo real. Pase una tarjeta para comprobar que llegan.';
    }

    public function render(): View
    {
        Gate::authorize('cameras.view');
        $notification = Cache::get(EventSnapshots::STATUS_KEY);

        return view('livewire.camera-manager', [
            'cameras' => Camera::accessibleTo(auth()->user())->with('doors.device')->orderBy('name')->get(),
            'canSubscribe' => $this->canSubscribe(),
            'notification' => $notification,
        ]);
    }

    private function camera(int $id): Camera
    {
        return Camera::accessibleTo(auth()->user())->with('doors')->findOrFail($id);
    }

    private function canSubscribe(): bool
    {
        return auth()->user()->hasRole('Administrador') && Gate::allows('integrations.configure');
    }

    private function authorizeSubscription(): void
    {
        abort_unless($this->canSubscribe(), 403);
    }

    /**
     * Doors of the accessible devices, from HikCentral and from the readers already seen in events.
     *
     * @return array<string, array{device_id: int, door_name: ?string, label: string}>
     */
    private function loadDoors(): array
    {
        $devices = app(CompanyAccess::class)->constrain(Device::query(), 'devices.company_id', auth()->user())->get()->keyBy('id');
        $doors = [];
        $add = function (string $code, ?int $deviceId, ?string $name) use (&$doors, $devices): void {
            if ($code !== '' && ($device = $devices->get($deviceId))) {
                $doors[$code] ??= ['device_id' => $device->id, 'door_name' => $name, 'label' => $device->name.' · '.($name ?: 'Puerta '.$code)];
            }
        };
        $hikcentral = HikCentralDevice::whereIn('device_id', $devices->keys())->pluck('device_id', 'index_code');
        if ($hikcentral->isNotEmpty()) {
            try {
                foreach (app(HikCentralClient::class)->rows(config('hikvision.hikcentral.doors_path')) as $row) {
                    $add((string) ($row['doorIndexCode'] ?? ''), $hikcentral[(string) ($row['acsDevIndexCode'] ?? '')] ?? null, $row['doorName'] ?? null);
                }
            } catch (Throwable $exception) {
                report($exception);
            }
        }
        DeviceReader::whereIn('device_id', $devices->keys())->whereNotNull('door_index_code')->get()
            ->each(fn (DeviceReader $reader) => $add((string) $reader->door_index_code, $reader->device_id, $reader->door_name));

        return $doors;
    }
}
