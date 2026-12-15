<?php

namespace App\Livewire;

use App\Jobs\PollDevice;
use App\Jobs\ProvisionRfid;
use App\Jobs\RunBackup;
use App\Jobs\SyncHikCentral;
use App\Models\Company;
use App\Models\Device;
use App\Models\DeviceReader;
use App\Models\Group;
use App\Models\HikCentralDevice;
use App\Models\HikCentralSync;
use App\Models\Movement;
use App\Models\Person;
use App\Models\Provisioning;
use App\Models\RfidAssignment;
use App\Models\RfidTag;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\ApplyGroupStatus;
use App\Services\HikCentralClient;
use App\Services\ImportInterfaceHDevice;
use App\Services\MovementQuery;
use App\Services\RfidService;
use App\Support\Audit;
use App\Support\AuditLog;
use App\Support\GoogleMapsLocation;
use App\Support\HikCentralEventTypes;
use App\Support\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Livewire\WithPagination;
use RuntimeException;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;
use Throwable;

#[Layout('components.layouts.app')]
class Workspace extends Component
{
    use WithFileUploads;
    use WithPagination;

    public const SECTIONS = [
        'summary' => ['Resumen', 'movements.view'],
        'people-events' => ['Eventos de personas', 'movements.view'],
        'vehicle-events' => ['Eventos de vehículos', 'movements.view'],
        'people' => ['Personal', 'people.manage'],
        'vehicles' => ['Vehículos', 'vehicles.manage'],
        'inactive-summary' => ['Resumen de inactivos', ['people.manage', 'vehicles.manage', 'rfid.manage', 'integrations.manage']],
        'inactive-people' => ['Personal inactivo', 'people.manage'],
        'inactive-vehicles' => ['Vehículos inactivos', 'vehicles.manage'],
        'inactive-rfid' => ['RFID inactivos', 'rfid.manage'],
        'inactive-groups' => ['Grupos inactivos', 'integrations.manage'],
        'rfid-tags' => ['RFID', 'rfid.manage'],
        'rfid' => ['Asignaciones RFID', 'rfid.manage'],
        'companies' => ['Empresas', 'settings.manage'],
        'devices' => ['Dispositivos', 'devices.manage'],
        'groups' => ['Grupos', 'integrations.manage'],
        'integrations' => ['HikCentral', 'integrations.manage'],
        'interfaceh' => ['API interfazH', 'integrations.manage'],
        'movements' => ['Movimientos y reportes', 'movements.view'],
        'audit' => ['Todas las operaciones', 'audit.view'],
        'audit-logins' => ['Inicios de sesión', 'audit.view'],
        'audit-people' => ['Personas', 'audit.view'],
        'audit-vehicles' => ['Vehículos', 'audit.view'],
        'audit-devices' => ['Dispositivos', 'audit.view'],
        'audit-companies' => ['Empresas', 'audit.view'],
        'audit-groups' => ['Grupos', 'audit.view'],
        'audit-rfid-tags' => ['Tarjetas RFID', 'audit.view'],
        'audit-rfid' => ['Asignaciones RFID', 'audit.view'],
        'audit-users' => ['Usuarios', 'audit.view'],
        'audit-roles' => ['Roles', 'audit.view'],
        'logs-hikcentral' => ['Logs de sync de HikCentral', 'integrations.manage'],
        'users' => ['Usuarios y roles', 'users.manage'],
        'backups' => ['Respaldos', 'backups.manage'],
        'smtp' => ['Correo SMTP', 'settings.manage'],
        'timezone' => ['Zona horaria', 'settings.manage'],
    ];

    public const MENU_GROUPS = [
        'Panel' => ['summary', 'people-events', 'vehicle-events'],
        'Operativos' => ['people', 'vehicles', 'rfid-tags', 'rfid', 'movements'],
        'Administrativos' => ['companies', 'devices', 'groups', 'users'],
        'Configuración' => ['backups', 'smtp', 'timezone', 'integrations', 'interfaceh'],
        'Logs' => ['logs-hikcentral'],
        'Auditorías' => ['audit', 'audit-logins', 'audit-people', 'audit-vehicles', 'audit-companies', 'audit-devices', 'audit-groups', 'audit-rfid-tags', 'audit-rfid', 'audit-users', 'audit-roles'],
        'Inactivos' => ['inactive-summary', 'inactive-people', 'inactive-vehicles', 'inactive-rfid', 'inactive-groups'],
    ];

    public const MENU_ICONS = [
        'summary' => 'M4 4h7v7H4zm9 0h7v7h-7zM4 13h7v7H4zm9 0h7v7h-7z',
        'people-events' => 'M12 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm-7 10v-2a4 4 0 0 1 4-4h6a4 4 0 0 1 4 4v2M3 15h3m12 0h3',
        'vehicle-events' => 'M5 13h14l-2-5H7l-2 5Zm0 0v4h14v-4M7 17v2m10-2v2M2 10h3m14 0h3',
        'people' => 'M16 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2m6-10a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm6-7.5a4 4 0 0 1 0 7.75M20 21v-2a4 4 0 0 0-3-3.87',
        'vehicles' => 'M3 13h18l-2-6H5l-2 6Zm0 0v5h18v-5M6 18v2m12-2v2M6 13v-2m12 2v-2',
        'inactive-summary' => 'M4 20V10m6 10V4m6 16v-7m4 7H2',
        'inactive-people' => 'M16 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2m6-10a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm8-6 4 4m0-4-4 4',
        'inactive-vehicles' => 'M3 13h18l-2-6H5l-2 6Zm0 0v5h18v-5M6 18v2m12-2v2M9 10h6',
        'inactive-rfid' => 'M3 5h18v14H3zM6 9h5m-5 4h3m7-3 4 4m0-4-4 4',
        'inactive-groups' => 'M9 3h6v5H9zM3 16h6v5H3zm12 0h6v5h-6zM12 8v4m-6 4v-4h12v4M2 2l20 20',
        'rfid' => 'M12 3 5 6v5c0 4.5 2.9 8.5 7 10 4.1-1.5 7-5.5 7-10V6l-7-3Zm-3 9h6m-3-3v6',
        'rfid-tags' => 'M3 5h18v14H3zM6 9h5m-5 4h3m6-4a4 4 0 0 1 0 6m3-8a7 7 0 0 1 0 10',
        'companies' => 'M3 21h18M5 21V3h10v18m0-12h4v12M9 7h2m-2 4h2m-2 4h2',
        'devices' => 'M4 4h16v13H4zM8 21h8m-4-4v4m-5-13h8m-8 4h5',
        'groups' => 'M9 3h6v5H9zM3 16h6v5H3zm12 0h6v5h-6zM12 8v4m-6 4v-4h12v4',
        'movements' => 'M4 19V5m0 14h16M7 15l4-4 3 2 5-6m-3 0h3v3',
        'integrations' => 'M8 7H5a2 2 0 0 0-2 2v8a2 2 0 0 0 2 2h3m8-12h3a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2h-3M8 12h8m-5-3 3 3-3 3',
        'interfaceh' => 'M5 4h14v16H5zM8 8h8m-8 4h8m-8 4h5',
        'audit' => 'M8 4h11v17H5V7h3m0-3v6m-3-3h6m-1 6h6m-6 4h6',
        'logs-hikcentral' => 'M4 5h16v14H4zM8 9h8m-8 3h8m-8 3h5',
        'users' => 'M16 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2m6-10a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm6 1 2 2 4-4',
        'backups' => 'M12 3v12m-5-5 5 5 5-5M5 17v4h14v-4',
        'smtp' => 'M3 6h18v12H3zm0 1 9 6 9-6',
        'timezone' => 'M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18Zm0-14v5l3 2',
    ];

    #[Locked]
    public string $section = 'vehicle-events';

    #[Locked]
    public array $appliedFilters = [];

    #[Locked]
    public string $generatedInterfaceHToken = '';

    public ?int $editingId = null;

    public string $name = '';

    public string $companyShortName = '';

    public string $number = '';

    public string $department = '';

    public bool $active = true;

    public bool $showPersonModal = false;

    public bool $showCompanyModal = false;

    public bool $showVehicleModal = false;

    public bool $showRfidModal = false;

    public bool $showAssignmentModal = false;

    public string $plate = '';

    public string $vehicleBrand = '';

    public string $vehicleModel = '';

    public string $vehicleVersion = '';

    public string $vehicleColor = '';

    public string $vehicleOwnership = '';

    public string $description = '';

    public ?TemporaryUploadedFile $vehiclePhoto = null;

    public string $currentVehiclePhotoPath = '';

    public string $personId = '';

    public string $vehicleId = '';

    public array $deviceIds = [];

    public string $model = '';

    public string $baseUrl = '';

    public string $username = '';

    public string $password = '';

    public string $location = '';

    public string $direction = 'unknown';

    public string $companyId = '';

    /** Company chosen per pending HikCentral device when more than one company exists. */
    public array $pendingCompany = [];

    public bool $readEnabled = false;

    public bool $writeEnabled = false;

    public string $email = '';

    public string $role = 'Operador';

    public string $search = '';

    public string $from = '';

    public string $to = '';

    public string $person = '';

    public string $vehicle = '';

    public string $device = '';

    public string $card = '';

    public string $smtpHost = '';

    public string $smtpPort = '587';

    public string $smtpScheme = 'smtp';

    public string $smtpUsername = '';

    public string $smtpPassword = '';

    public string $smtpFromAddress = '';

    public string $smtpFromName = '';

    public string $smtpTestTo = '';

    #[Locked]
    public bool $smtpPasswordSet = false;

    public string $hikcentralUrl = '';

    public string $hikcentralKey = '';

    public string $hikcentralSecret = '';

    public string $hikcentralCaBundle = '';

    public string $hikcentralTlsPin = '';

    public array $hikcentralEventTypes = [];

    public array $hikcentralSync = [];

    public string $hikcentralInactiveGroup = '';

    public string $hikcentralVehicleGroup = '';

    #[Locked]
    public bool $hikcentralKeySet = false;

    #[Locked]
    public bool $hikcentralSecretSet = false;

    public string $timezone = 'UTC';

    public function mount(string $section = 'vehicle-events'): void
    {
        abort_unless(isset(self::SECTIONS[$section]), 404);
        $this->section = $section;
        self::authorizeSection($section);
        $this->from = now(Settings::timezone())->subDays(7)->format('Y-m-d');
        $this->to = now(Settings::timezone())->format('Y-m-d');
        $this->appliedFilters = $this->filters();
        if ($section === 'smtp') {
            $this->loadSmtp();
        }
        if ($section === 'integrations') {
            $this->loadHikcentral();
            $this->hikcentralSync = HikCentralSync::all()->mapWithKeys(fn (HikCentralSync $sync) => [
                $sync->resource => ['enabled' => $sync->enabled, 'minutes' => $sync->interval_minutes],
            ])->all();
            $this->hikcentralEventTypes = array_map('strval', HikCentralEventTypes::selected());
        }
        $this->timezone = Settings::timezone();
    }

    private function loadHikcentral(): void
    {
        $defaults = config('hikvision.hikcentral');
        $saved = Settings::get('hikcentral_url') !== null;
        $this->hikcentralUrl = Settings::get('hikcentral_url', $defaults['url'] ?? '');
        $this->hikcentralCaBundle = $saved
            ? Settings::get('hikcentral_ca_bundle', '')
            : ($defaults['ca_bundle'] ?? '');
        $this->hikcentralTlsPin = $saved
            ? (string) Settings::get('hikcentral_tls_pin', '')
            : ($defaults['tls_pin'] ?? '');
        $this->hikcentralInactiveGroup = (string) Settings::get(ApplyGroupStatus::HIKCENTRAL_SETTING, '');
        $this->hikcentralVehicleGroup = (string) Settings::get(ApplyGroupStatus::HIKCENTRAL_VEHICLE_SETTING, '');
        $this->hikcentralKey = '';
        $this->hikcentralSecret = '';
        $this->hikcentralKeySet = (bool) ($saved ? Settings::get('hikcentral_key') : $defaults['key']);
        $this->hikcentralSecretSet = (bool) ($saved ? Settings::get('hikcentral_secret') : $defaults['secret']);
    }

    public function saveHikcentral(): void
    {
        Gate::authorize('integrations.manage');
        Gate::authorize('settings.manage');
        $current = Settings::hikcentral();
        $this->hikcentralUrl = rtrim(trim($this->hikcentralUrl), '/');
        $this->hikcentralCaBundle = trim($this->hikcentralCaBundle);
        $this->hikcentralTlsPin = trim($this->hikcentralTlsPin);
        $this->validate([
            'hikcentralUrl' => ['required', 'url:https', 'max:255'],
            'hikcentralKey' => [Rule::requiredIf(! $current['key']), 'nullable', 'string', 'max:255', 'regex:/^[\x21-\x7E]+$/'],
            'hikcentralSecret' => [Rule::requiredIf(! $current['secret']), 'nullable', 'string', 'max:255'],
            'hikcentralCaBundle' => ['nullable', 'string', 'max:1024'],
            'hikcentralTlsPin' => ['nullable', 'string', 'regex:'.HikCentralClient::PIN_PATTERN],
        ]);
        $parts = parse_url($this->hikcentralUrl);
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || ($parts['path'] ?? '') !== '') {
            $this->addError('hikcentralUrl', 'Use solamente https://host y puerto opcional, sin credenciales, ruta ni /artemis.');

            return;
        }
        if ($this->hikcentralCaBundle !== '' && (! str_starts_with($this->hikcentralCaBundle, '/')
            || ! is_file($this->hikcentralCaBundle) || ! is_readable($this->hikcentralCaBundle))) {
            $this->addError('hikcentralCaBundle', 'Indique la ruta absoluta de un archivo de certificados CA legible en el servidor.');

            return;
        }
        DB::transaction(function () use ($current): void {
            Settings::put([
                'hikcentral_url' => $this->hikcentralUrl,
                'hikcentral_key' => Crypt::encryptString($this->hikcentralKey !== '' ? $this->hikcentralKey : $current['key']),
                'hikcentral_secret' => Crypt::encryptString($this->hikcentralSecret !== '' ? $this->hikcentralSecret : $current['secret']),
                'hikcentral_ca_bundle' => $this->hikcentralCaBundle !== '' ? $this->hikcentralCaBundle : null,
                'hikcentral_tls_pin' => $this->hikcentralTlsPin !== '' ? $this->hikcentralTlsPin : null,
            ]);
            Audit::record('settings.hikcentral.updated', properties: [
                'url' => $this->hikcentralUrl,
                'key_changed' => $this->hikcentralKey !== '',
                'secret_changed' => $this->hikcentralSecret !== '',
                'custom_ca' => $this->hikcentralCaBundle !== '',
                'tls_pin' => $this->hikcentralTlsPin !== '' ? $this->hikcentralTlsPin : null,
            ]);
        });
        $this->loadHikcentral();
        $this->notify('Configuración de HikCentral guardada. Se usará en las próximas solicitudes de importación.');
    }

    public function fetchHikcentralPin(): void
    {
        Gate::authorize('integrations.manage');
        Gate::authorize('settings.manage');
        $this->resetErrorBag('hikcentralTlsPin');
        try {
            $this->hikcentralTlsPin = HikCentralClient::serverPin(rtrim(trim($this->hikcentralUrl), '/'));
        } catch (RuntimeException $exception) {
            $this->addError('hikcentralTlsPin', $exception->getMessage());

            return;
        }
        $this->notify('Huella obtenida. Compruebe que corresponde a su servidor HikCentral y guarde la configuración.');
    }

    private function loadSmtp(): void
    {
        $this->smtpHost = Settings::get('smtp_host', '');
        $this->smtpPort = Settings::get('smtp_port', '587');
        $this->smtpScheme = Settings::get('smtp_scheme', 'smtp');
        $this->smtpUsername = Settings::get('smtp_username', '');
        $this->smtpPassword = '';
        $this->smtpPasswordSet = Settings::get('smtp_password') !== null;
        $this->smtpFromAddress = Settings::get('smtp_from_address', '');
        $this->smtpFromName = Settings::get('smtp_from_name', config('app.name'));
        $this->smtpTestTo = auth()->user()->email;
    }

    public function saveSmtp(): void
    {
        Gate::authorize('settings.manage');
        $this->validate([
            'smtpHost' => ['required', 'string', 'max:255', 'regex:/^[A-Za-z0-9.-]+$/'],
            'smtpPort' => 'required|integer|between:1,65535',
            'smtpScheme' => ['required', Rule::in(['smtp', 'smtps'])],
            'smtpUsername' => 'nullable|string|max:255',
            'smtpPassword' => 'nullable|string|max:255',
            'smtpFromAddress' => 'required|email|max:255',
            'smtpFromName' => 'required|string|max:255',
        ]);
        $values = [
            'smtp_host' => $this->smtpHost,
            'smtp_port' => (string) (int) $this->smtpPort,
            'smtp_scheme' => $this->smtpScheme,
            'smtp_username' => $this->smtpUsername !== '' ? $this->smtpUsername : null,
            'smtp_from_address' => $this->smtpFromAddress,
            'smtp_from_name' => $this->smtpFromName,
        ];
        if ($this->smtpUsername === '') {
            $values['smtp_password'] = null;
        } elseif ($this->smtpPassword !== '') {
            $values['smtp_password'] = Crypt::encryptString($this->smtpPassword);
        }
        Settings::put($values);
        Settings::applyRuntimeConfig();
        Audit::record('settings.smtp.updated', properties: [
            'host' => $this->smtpHost,
            'port' => (int) $this->smtpPort,
            'scheme' => $this->smtpScheme,
            'from' => $this->smtpFromAddress,
            'password_changed' => array_key_exists('smtp_password', $values),
        ]);
        $this->loadSmtp();
        $this->notify('Configuración SMTP guardada.');
    }

    public function sendTestMail(): void
    {
        Gate::authorize('settings.manage');
        $this->validate(['smtpTestTo' => 'required|email|max:255']);
        if (! Settings::get('smtp_host')) {
            $this->addError('smtpTestTo', 'Guarde la configuración SMTP antes de enviar una prueba.');

            return;
        }
        try {
            Mail::mailer('smtp')->raw('Correo de prueba de SmartGate. La configuración SMTP funciona correctamente.', function ($message) {
                $message->to($this->smtpTestTo)->subject('Prueba SMTP · SmartGate');
            });
        } catch (Throwable $exception) {
            Audit::record('settings.smtp.test_failed', properties: ['to' => $this->smtpTestTo]);
            $this->addError('smtpTestTo', 'No se pudo enviar el correo: '.Str::limit($exception->getMessage(), 200));

            return;
        }
        Audit::record('settings.smtp.tested', properties: ['to' => $this->smtpTestTo]);
        $this->notify('Correo de prueba enviado a '.$this->smtpTestTo.'.');
    }

    public function saveTimezone(): void
    {
        Gate::authorize('settings.manage');
        $this->validate(['timezone' => ['required', 'string', Rule::in(timezone_identifiers_list())]]);
        $previous = Settings::timezone();
        Settings::put(['timezone' => $this->timezone]);
        Settings::applyRuntimeConfig();
        Audit::record('settings.timezone.updated', properties: ['before' => $previous, 'after' => $this->timezone]);
        $this->notify('Zona horaria guardada.');
    }

    private function notify(string $message): void
    {
        session()->flash('status', $message);
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function resetForm(): void
    {
        $this->reset(['editingId', 'name', 'companyShortName', 'number', 'department', 'active', 'plate', 'vehicleBrand', 'vehicleModel', 'vehicleVersion', 'vehicleColor', 'vehicleOwnership', 'description', 'vehiclePhoto', 'currentVehiclePhotoPath', 'personId', 'vehicleId', 'deviceIds', 'model', 'baseUrl', 'username', 'password', 'location', 'direction', 'companyId', 'readEnabled', 'writeEnabled', 'email', 'role']);
        $this->resetValidation();
    }

    public function createCompany(): void
    {
        Gate::authorize('settings.manage');
        $this->resetForm();
        $this->showCompanyModal = true;
    }

    public function editCompany(int $id): void
    {
        Gate::authorize('settings.manage');
        $company = Company::findOrFail($id);
        $this->resetForm();
        $this->editingId = $company->id;
        $this->name = $company->name;
        $this->companyShortName = $company->short_name;
        $this->location = $company->location ?? '';
        $this->showCompanyModal = true;
    }

    public function closeCompanyModal(): void
    {
        $this->showCompanyModal = false;
        $this->resetForm();
    }

    public function saveCompany(): void
    {
        Gate::authorize('settings.manage');
        $this->name = trim($this->name);
        $this->companyShortName = trim($this->companyShortName);
        $this->location = trim($this->location);
        $values = $this->validate([
            'name' => 'required|string|max:255',
            'companyShortName' => 'required|string|max:255',
            'location' => 'nullable|string|max:'.GoogleMapsLocation::MAX_URL_LENGTH,
        ], attributes: ['companyShortName' => 'nombre corto', 'location' => 'ubicación']);

        $location = $values['location'] ?? '';
        if ($location !== '' && GoogleMapsLocation::url($location) === null) {
            $this->addError('location', 'Ingrese una dirección, coordenadas válidas o un enlace HTTPS de Google Maps. Si el enlace es demasiado largo, use Compartir → Copiar enlace.');

            return;
        }

        DB::transaction(function () use ($values, $location): void {
            $company = $this->editingId === null ? new Company : Company::lockForUpdate()->findOrFail($this->editingId);
            $company->fill([
                'name' => $values['name'],
                'short_name' => $values['companyShortName'],
                'location' => $location === '' ? null : $location,
            ])->save();
        });

        $this->closeCompanyModal();
        $this->notify('Empresa guardada.');
    }

    public function deleteCompany(int $id): void
    {
        Gate::authorize('settings.manage');
        DB::transaction(fn () => Company::lockForUpdate()->findOrFail($id)->delete());
        $this->resetPage();
        $this->notify('Empresa eliminada.');
    }

    public function createPerson(): void
    {
        Gate::authorize('people.manage');
        $this->resetForm();
        $this->showPersonModal = true;
    }

    public function editPerson(int $id): void
    {
        Gate::authorize('people.manage');
        $this->resetForm();
        $person = Person::findOrFail($id);
        $this->editingId = $id;
        $this->name = $person->name;
        $this->number = $person->employee_number;
        $this->department = $person->department ?? '';
        $this->active = $person->active;
        $this->showPersonModal = true;
    }

    public function closePersonModal(): void
    {
        $this->showPersonModal = false;
        $this->resetForm();
    }

    public function savePerson(): void
    {
        Gate::authorize('people.manage');
        $this->validate([
            'name' => 'required|string|max:255',
            'number' => ['required', 'regex:/^[a-zA-Z0-9_-]{1,32}$/', Rule::unique('people', 'employee_number')->ignore($this->editingId)],
            'department' => 'nullable|string|max:255',
            'active' => 'required|boolean',
        ]);
        DB::transaction(function () {
            $person = $this->editingId ? Person::lockForUpdate()->findOrFail($this->editingId) : new Person;
            if ($person->exists && ($person->employee_number !== $this->number || ! $this->active)
                && $person->assignments()->whereNull('revoked_at')->exists()) {
                $this->addError('number', 'Revoque primero los RFID activos y espere su confirmación en los equipos.');

                return;
            }
            if ($person->exists && Provisioning::whereHas('assignment', fn ($q) => $q->where('person_id', $person->id))
                ->where('operation', 'delete')->where('status', '!=', 'applied')->exists()
                && ($person->employee_number !== $this->number || ! $this->active)) {
                $this->addError('number', 'Existen revocaciones pendientes.');

                return;
            }
            $person->fill(['name' => $this->name, 'employee_number' => $this->number, 'department' => $this->department, 'active' => $this->active])->save();
            $this->resetForm();
            $this->showPersonModal = false;
            $this->notify('Personal guardado.');
        });
    }

    public function editVehicle(int $id): void
    {
        Gate::authorize('vehicles.manage');
        $this->resetForm();
        $vehicle = Vehicle::findOrFail($id);
        $this->editingId = $id;
        $this->plate = $vehicle->plate;
        $this->vehicleBrand = $vehicle->brand ?? '';
        $this->vehicleModel = $vehicle->model ?? '';
        $this->vehicleVersion = $vehicle->version ?? '';
        $this->vehicleColor = $vehicle->color ?? '';
        $this->vehicleOwnership = $vehicle->ownership ?? '';
        $this->active = $vehicle->active;
        $this->currentVehiclePhotoPath = $vehicle->photo_path ?? '';
        $this->showVehicleModal = true;
    }

    public function createVehicle(): void
    {
        Gate::authorize('vehicles.manage');
        $this->resetForm();
        $this->showVehicleModal = true;
    }

    public function closeVehicleModal(): void
    {
        $this->showVehicleModal = false;
        $this->resetForm();
    }

    public function saveVehicle(): void
    {
        Gate::authorize('vehicles.manage');
        $this->plate = mb_strtoupper(trim($this->plate));
        $this->validate([
            'plate' => ['required', 'string', 'max:32', Rule::unique('vehicles')->ignore($this->editingId)],
            'vehicleBrand' => 'required|string|max:100',
            'vehicleModel' => 'required|string|max:100',
            'vehicleVersion' => 'required|string|max:100',
            'vehicleColor' => 'required|string|max:64',
            'vehicleOwnership' => ['required', Rule::in(array_keys(Vehicle::OWNERSHIP_TYPES))],
            'active' => 'required|boolean',
            'vehiclePhoto' => 'nullable|image|mimes:jpeg,png,webp|max:5120',
        ]);
        $vehicle = $this->editingId ? Vehicle::findOrFail($this->editingId) : new Vehicle;
        $previousPhotoPath = $vehicle->photo_path;
        $newPhotoPath = $this->vehiclePhoto?->store('vehicles', 'local');
        if ($this->vehiclePhoto && $newPhotoPath === false) {
            throw new RuntimeException('No se pudo guardar la fotografía del vehículo.');
        }
        try {
            DB::transaction(function () use ($vehicle, $newPhotoPath) {
                $vehicle->fill([
                    'plate' => $this->plate,
                    'brand' => $this->vehicleBrand,
                    'model' => $this->vehicleModel,
                    'version' => $this->vehicleVersion,
                    'color' => $this->vehicleColor,
                    'ownership' => $this->vehicleOwnership,
                    'active' => $this->active,
                    'description' => implode(' · ', [$this->vehicleBrand, $this->vehicleModel, $this->vehicleVersion, $this->vehicleColor]),
                    'photo_path' => $newPhotoPath ?: $vehicle->photo_path,
                ])->save();
            });
        } catch (Throwable $exception) {
            if ($newPhotoPath && ! Storage::disk('local')->delete($newPhotoPath)) {
                throw new RuntimeException('No se pudo limpiar la fotografía después de fallar el registro del vehículo.', previous: $exception);
            }

            throw $exception;
        }
        if ($newPhotoPath && $previousPhotoPath && ! Storage::disk('local')->delete($previousPhotoPath)) {
            throw new RuntimeException('El vehículo se guardó, pero no se pudo eliminar su fotografía anterior.');
        }
        $this->resetForm();
        $this->showVehicleModal = false;
        $this->notify('Vehículo guardado.');
    }

    public function createRfid(): void
    {
        Gate::authorize('rfid.manage');
        $this->resetForm();
        $this->showRfidModal = true;
    }

    public function closeRfidModal(): void
    {
        $this->showRfidModal = false;
        $this->resetForm();
    }

    public function saveRfid(): void
    {
        Gate::authorize('rfid.manage');
        $this->validate([
            'number' => ['required', 'regex:/^[0-9]{1,32}$/', Rule::unique('rfid_tags', 'number')],
        ]);
        RfidTag::create(['number' => $this->number]);
        $this->closeRfidModal();
        $this->notify('RFID registrado.');
    }

    public function createAssignment(): void
    {
        Gate::authorize('rfid.manage');
        $this->resetForm();
        $this->showAssignmentModal = true;
    }

    public function closeAssignmentModal(): void
    {
        $this->showAssignmentModal = false;
        $this->resetForm();
    }

    public function assign(RfidService $service): void
    {
        Gate::authorize('rfid.manage');
        $this->validate([
            'number' => ['required', 'regex:/^[0-9]{1,32}$/', Rule::exists('rfid_tags', 'number')],
            'personId' => 'nullable|integer|exists:people,id',
            'vehicleId' => 'nullable|integer|exists:vehicles,id',
            'deviceIds' => 'array',
            'deviceIds.*' => 'integer|distinct|exists:devices,id',
        ]);
        $service->assign($this->number, $this->personId ? (int) $this->personId : null, $this->vehicleId ? (int) $this->vehicleId : null, $this->deviceIds, auth()->user());
        $this->closeAssignmentModal();
        $this->notify('RFID asignado localmente. Verifique la confirmación de cada dispositivo.');
    }

    public function revoke(int $id, RfidService $service): void
    {
        Gate::authorize('rfid.manage');
        $service->revoke($id);
        $this->notify('Revocación local registrada. Las bajas remotas quedan en cola.');
    }

    public function editDevice(int $id): void
    {
        Gate::authorize('devices.manage');
        $this->resetForm();
        $device = Device::findOrFail($id);
        $this->editingId = $id;
        $this->name = $device->name;
        $this->model = $device->model;
        $this->baseUrl = $device->base_url ?? ($device->ip_address ? 'http://'.$device->ip_address : '');
        $this->username = $device->username ?? '';
        $this->location = $device->location ?? '';
        $this->direction = $device->direction;
        $this->companyId = (string) ($device->company_id ?? '');
        $this->readEnabled = $device->read_enabled;
        $this->writeEnabled = $device->write_enabled;
    }

    public function setReaderDirection(int $id, string $direction): void
    {
        Gate::authorize('devices.manage');
        if (! array_key_exists($direction, DeviceReader::DIRECTIONS)) {
            $this->addError('readerDirection', 'Seleccione un sentido válido.');

            return;
        }
        DB::transaction(function () use ($id, $direction): void {
            $reader = DeviceReader::with('device')->lockForUpdate()->findOrFail($id);
            $reader->update(['direction' => $direction]);
            // Movement direction is derived from the reader, so recorded movements follow the correction.
            Movement::where('device_reader_id', $reader->id)->update(['direction' => DeviceReader::directionFor($reader->device, $reader)]);
        });
        $this->notify('Sentido del lector actualizado.');
    }

    public function addHikcentralDevice(int $id): void
    {
        Gate::authorize('devices.manage');
        $companyId = $this->companyForNewDevice($this->pendingCompany[$id] ?? null);
        if ($companyId === false) {
            $this->addError('device', 'Seleccione la empresa a la que pertenece el dispositivo antes de agregarlo.');

            return;
        }
        $device = DB::transaction(function () use ($id, $companyId): ?Device {
            $entry = HikCentralDevice::lockForUpdate()->findOrFail($id);
            if ($entry->device_id !== null || $entry->removed_at !== null) {
                return null;
            }
            $device = Device::create([
                'source' => 'hikcentral',
                'company_id' => $companyId,
                'external_id' => ctype_digit($entry->index_code) ? (int) $entry->index_code : null,
                'name' => $entry->name,
                'model' => ImportInterfaceHDevice::modelFromSerial($entry->code) ?? ($entry->treaty_type ?? 'Sin modelo'),
                'ip_address' => $entry->ip_address,
                'port' => $entry->port,
                'serial' => $entry->code,
                'type' => $entry->treaty_type,
                'online' => $entry->online,
                'location' => '',
                'read_enabled' => false,
                'write_enabled' => false,
            ]);
            $entry->device()->associate($device)->save();

            return $device;
        });
        if (! $device) {
            $this->addError('device', 'El dispositivo ya fue agregado o ya no existe en HikCentral.');

            return;
        }
        unset($this->pendingCompany[$id]);
        $this->editDevice($device->id);
        $this->notify('Dispositivo agregado. Complete la URL ISAPI, credenciales y ubicación antes de habilitar lectura o escritura.');
    }

    /**
     * Resolves the company for a new device: the only company when there is one, the chosen one when there are several
     * (false if none was chosen), or null when no companies exist.
     */
    private function companyForNewDevice(int|string|null $chosen): int|null|false
    {
        $companies = Company::query()->limit(2)->count();
        if ($companies === 0) {
            return null;
        }
        if ($companies === 1) {
            return Company::query()->value('id');
        }
        $chosen = ctype_digit((string) $chosen) ? (int) $chosen : 0;

        return $chosen > 0 && Company::whereKey($chosen)->exists() ? $chosen : false;
    }

    /**
     * Removes a device that never recorded evidence. Its HikCentral catalog entry becomes pending again.
     */
    public function deleteDevice(int $id): void
    {
        Gate::authorize('devices.manage');
        $deleted = DB::transaction(function () use ($id): bool {
            $device = Device::lockForUpdate()->findOrFail($id);
            if (Movement::where('device_id', $device->id)->exists() || Provisioning::where('device_id', $device->id)->exists()) {
                return false;
            }
            HikCentralDevice::where('device_id', $device->id)->update(['device_id' => null]);
            $device->delete();

            return true;
        });
        if (! $deleted) {
            $this->addError('device', 'No se puede eliminar un dispositivo con movimientos o envíos de RFID registrados. Deshabilite su lectura y escritura en su lugar.');

            return;
        }
        if ($this->editingId === $id) {
            $this->resetForm();
        }
        $this->resetPage();
        $this->notify('Dispositivo eliminado. Si sigue en HikCentral, vuelve a aparecer en «Disponibles en HikCentral».');
    }

    public function saveDevice(): void
    {
        Gate::authorize('devices.manage');
        $device = $this->editingId ? Device::findOrFail($this->editingId) : null;
        if ($device
            && $this->password === ''
            && $this->name === $device->name
            && $this->model === $device->model
            && $this->baseUrl === ($device->base_url ?? ($device->ip_address ? 'http://'.$device->ip_address : ''))
            && $this->username === ($device->username ?? '')
            && $this->location === ($device->location ?? '')
            && $this->direction === $device->direction
            && $this->readEnabled === $device->read_enabled
            && $this->writeEnabled === $device->write_enabled) {
            $values = $this->validate([
                'companyId' => [Rule::requiredIf(fn () => Company::query()->limit(2)->count() >= 2), 'nullable', 'integer', 'exists:companies,id'],
            ], attributes: ['companyId' => 'empresa']);
            $companyId = ($values['companyId'] ?? '') !== '' ? (int) $values['companyId'] : Company::onlyOne()?->id;
            DB::transaction(fn () => Device::lockForUpdate()->findOrFail($device->id)->update(['company_id' => $companyId]));
            $this->resetForm();
            $this->notify('Empresa del dispositivo actualizada.');

            return;
        }

        $this->baseUrl = rtrim($this->baseUrl, '/');
        $this->validate([
            'name' => 'required|string|max:255', 'model' => 'required|string|max:255',
            'baseUrl' => ['required', 'url:http,https', 'max:255', Rule::unique('devices', 'base_url')->ignore($this->editingId)],
            'username' => 'required|string|max:255',
            'password' => ($this->editingId ? 'nullable' : 'required').'|string|max:255',
            'location' => 'required|string|max:255',
            'direction' => ['required', Rule::in(['entry', 'exit', 'unknown'])],
            'companyId' => [Rule::requiredIf(fn () => Company::query()->limit(2)->count() >= 2), 'nullable', 'integer', 'exists:companies,id'],
        ], attributes: ['companyId' => 'empresa']);
        $parts = parse_url($this->baseUrl);
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || ! in_array($parts['path'] ?? '', ['', '/'], true)) {
            $this->addError('baseUrl', 'Use solamente esquema, host y puerto, sin credenciales ni ruta.');

            return;
        }
        DB::transaction(function () {
            $device = $this->editingId ? Device::findOrFail($this->editingId) : new Device;
            if ($device->exists && $device->base_url !== null && $device->base_url !== $this->baseUrl) {
                $this->addError('baseUrl', 'La dirección identifica al equipo y no se puede cambiar. Registre otro dispositivo.');

                return;
            }
            $values = [
                'name' => $this->name, 'model' => $this->model, 'base_url' => $this->baseUrl,
                'username' => $this->username, 'location' => $this->location, 'direction' => $this->direction,
                'company_id' => $this->companyId !== '' ? (int) $this->companyId : Company::onlyOne()?->id,
                'read_enabled' => $this->readEnabled, 'write_enabled' => $this->writeEnabled,
            ];
            if ($this->password !== '') {
                $values['password'] = $this->password;
            } elseif ($device->password === null) {
                $this->addError('password', 'Capture la contraseña del equipo.');

                return;
            }
            $device->fill($values)->save();
            $this->resetForm();
            $this->notify('Dispositivo guardado.');
        });
    }

    public function poll(int $id): void
    {
        Gate::authorize('devices.manage');
        $device = Device::findOrFail($id);
        if (! $device->read_enabled) {
            $this->addError('device', 'Habilite la lectura después de validar ISAPI.');

            return;
        }
        Audit::record('device.events.requested', $device);
        PollDevice::dispatch($id);
        $this->notify('Lectura solicitada. Consulte el estado del equipo y la auditoría.');
    }

    public function retryProvisioning(int $id): void
    {
        Gate::authorize('rfid.manage');
        $item = Provisioning::findOrFail($id);
        abort_unless($item->status === 'failed', 422);
        Audit::record('device.rfid.retry', $item);
        ProvisionRfid::dispatch($id);
        $this->notify('Reintento solicitado.');
    }

    public function saveHikcentralSync(): void
    {
        Gate::authorize('integrations.manage');
        Gate::authorize('settings.manage');
        $rules = [];
        $labels = [];
        foreach (HikCentralSync::RESOURCES as $resource => $label) {
            $rules["hikcentralSync.$resource.enabled"] = ['required', 'boolean'];
            $rules["hikcentralSync.$resource.minutes"] = ['required', 'integer', 'between:0,'.HikCentralSync::MAX_INTERVAL];
            $labels["hikcentralSync.$resource.enabled"] = "habilitar $label";
            $labels["hikcentralSync.$resource.minutes"] = "frecuencia de $label";
        }
        $rules['hikcentralEventTypes'] = ['array'];
        $rules['hikcentralEventTypes.*'] = ['distinct', Rule::in(array_map('strval', array_keys(HikCentralEventTypes::all())))];
        $labels['hikcentralEventTypes.*'] = 'tipo de evento';
        $validated = $this->validate($rules, attributes: $labels)['hikcentralSync'];
        $types = array_map('intval', $this->hikcentralEventTypes);
        if ($validated['events']['enabled'] && $types === []) {
            $this->addError('hikcentralEventTypes', 'Seleccione al menos un tipo de evento para leer.');

            return;
        }
        DB::transaction(function () use ($validated, $types): void {
            $selection = [];
            foreach ($validated as $resource => $values) {
                $sync = HikCentralSync::query()->lockForUpdate()->findOrFail($resource);
                $enabled = (bool) $values['enabled'];
                $sync->update([
                    'enabled' => $enabled,
                    'interval_minutes' => (int) $values['minutes'],
                    'configured_by' => $resource === 'cards' && $enabled ? auth()->id() : null,
                    'last_started_at' => $enabled && ! $sync->enabled ? null : $sync->last_started_at,
                ]);
                $selection[$resource] = ['enabled' => $sync->enabled, 'minutes' => $sync->interval_minutes];
            }
            Settings::put([HikCentralEventTypes::SETTING => json_encode($types)]);
            Audit::record('settings.hikcentral.sync.updated', properties: $selection + ['event_types' => $types]);
        });
        $this->notify('Preferencias de sincronización guardadas.');
    }

    public function saveHikcentralInactiveGroup(ApplyGroupStatus $status): void
    {
        Gate::authorize('integrations.manage');
        Gate::authorize('settings.manage');
        $this->validate([
            'hikcentralInactiveGroup' => ['nullable', 'string', Rule::exists('groups', 'hikcentral_index_code'), Rule::notIn([$this->hikcentralVehicleGroup])],
        ], ['hikcentralInactiveGroup.not_in' => 'El grupo de bajas no puede ser el mismo que el grupo de vehículos.'],
            ['hikcentralInactiveGroup' => 'grupo de bajas']);
        $code = $this->hikcentralInactiveGroup;
        $deactivated = DB::transaction(function () use ($code, $status): int {
            Settings::put([ApplyGroupStatus::HIKCENTRAL_SETTING => $code !== '' ? $code : null]);
            $group = $status->hikcentralInactiveGroup();
            $deactivated = $group ? $status->applyToGroup($group) : 0;
            Audit::record('settings.hikcentral.inactive_group.updated', $group, [
                'group' => $group?->name,
                'hikcentral_index_code' => $group?->hikcentral_index_code,
                'deactivated' => $deactivated,
            ]);

            return $deactivated;
        });
        $this->notify($code === ''
            ? 'Grupo de bajas deshabilitado.'
            : "Grupo de bajas guardado. Personas dadas de baja: $deactivated.");
    }

    public function saveHikcentralVehicleGroup(ApplyGroupStatus $status): void
    {
        Gate::authorize('integrations.manage');
        Gate::authorize('settings.manage');
        $this->validate([
            'hikcentralVehicleGroup' => ['nullable', 'string', Rule::exists('groups', 'hikcentral_index_code'), Rule::notIn([$this->hikcentralInactiveGroup])],
        ], ['hikcentralVehicleGroup.not_in' => 'El grupo de vehículos no puede ser el mismo que el grupo de bajas.'],
            ['hikcentralVehicleGroup' => 'grupo de vehículos']);
        $code = $this->hikcentralVehicleGroup;
        $deactivated = DB::transaction(function () use ($code, $status): int {
            Settings::put([ApplyGroupStatus::HIKCENTRAL_VEHICLE_SETTING => $code !== '' ? $code : null]);
            $group = $status->hikcentralVehicleGroup();
            $deactivated = $group ? $status->applyToGroup($group) : 0;
            Audit::record('settings.hikcentral.vehicle_group.updated', $group, [
                'group' => $group?->name,
                'hikcentral_index_code' => $group?->hikcentral_index_code,
                'deactivated' => $deactivated,
            ]);

            return $deactivated;
        });
        $this->notify($code === ''
            ? 'Grupo de vehículos deshabilitado.'
            : "Grupo de vehículos guardado. Registros retirados de Personal: $deactivated. Sus tarjetas se registrarán como tags de vehículo en la próxima sincronización de Tarjetas.");
    }

    public function syncHikcentralNow(): void
    {
        Gate::authorize('integrations.manage');
        if (! HikCentralSync::enabled()->exists()) {
            $this->addError('hikcentralSync', 'Habilite al menos un recurso antes de sincronizar.');

            return;
        }
        if (! Settings::get('hikcentral_url', config('hikvision.hikcentral.url') ?? '')
            || ! Settings::get('hikcentral_key', config('hikvision.hikcentral.key') ?? '')
            || ! Settings::get('hikcentral_secret', config('hikvision.hikcentral.secret') ?? '')) {
            $this->addError('hikcentralSync', 'Configure la URL, Key y Secret de HikCentral antes de sincronizar.');

            return;
        }
        Audit::record('hikcentral.sync.requested');
        SyncHikCentral::dispatch(manual: true);
        $this->notify('Sincronización solicitada. Si ya hay otra en curso, vuelva a intentarlo cuando termine. Consulte la auditoría para ver el resultado.');
    }

    public function generateInterfaceHToken(): void
    {
        Gate::authorize('integrations.manage');
        $token = bin2hex(random_bytes(32));
        $now = now();

        DB::transaction(function () use ($token, $now): void {
            DB::table('interfaceh_api_tokens')->upsert([[
                'id' => 1,
                'token_hash' => hash('sha256', $token),
                'active' => true,
                'created_by' => auth()->id(),
                'created_at' => $now,
                'updated_at' => $now,
            ]], ['id'], ['token_hash', 'active', 'created_by', 'created_at', 'updated_at']);
            Audit::record('interfaceh.token.generated');
        });

        $this->generatedInterfaceHToken = $token;
        $this->notify('Token generado. Cópielo ahora y configúrelo en interfazH; no podrá volver a consultarlo.');
    }

    public function revokeInterfaceHToken(): void
    {
        Gate::authorize('integrations.manage');
        $this->generatedInterfaceHToken = '';
        $revoked = DB::transaction(function (): int {
            $revoked = DB::table('interfaceh_api_tokens')->where('id', 1)->where('active', true)
                ->update(['active' => false, 'updated_at' => now()]);
            if ($revoked) {
                Audit::record('interfaceh.token.revoked');
            }

            return $revoked;
        });

        if ($revoked) {
            $this->notify('Token revocado. La API ya no aceptará ese acceso.');

            return;
        }

        $this->notify('No hay un token activo para revocar.');
    }

    public function backup(): void
    {
        Gate::authorize('backups.manage');
        Audit::record('backup.requested');
        RunBackup::dispatch();
        $this->notify('Respaldo solicitado. Se mostrará solamente cuando finalice correctamente.');
    }

    public function editUser(int $id): void
    {
        Gate::authorize('users.manage');
        $this->resetForm();
        $user = User::findOrFail($id);
        $this->editingId = $id;
        $this->name = $user->name;
        $this->email = $user->email;
        $this->role = $user->roles->first()?->name ?? 'Operador';
    }

    public function saveUser(): void
    {
        Gate::authorize('users.manage');
        $this->validate([
            'name' => 'required|string|max:255',
            'email' => ['required', 'email', 'max:255', Rule::unique('users')->ignore($this->editingId)],
            'password' => ($this->editingId ? 'nullable' : 'required').'|string|min:12|max:128',
            'role' => ['required', Rule::exists('roles', 'name')->where('guard_name', 'web')],
        ]);
        DB::transaction(function () {
            $user = $this->editingId ? User::lockForUpdate()->findOrFail($this->editingId) : new User;
            if ($user->id === auth()->id() && $this->role !== 'Administrador') {
                $this->addError('role', 'No puede quitarse su propio acceso administrativo.');

                return;
            }
            $before = $user->exists ? ['name' => $user->name, 'email' => $user->email, 'roles' => $user->getRoleNames()->all()] : null;
            $user->fill(['name' => $this->name, 'email' => $this->email]);
            if ($this->password !== '') {
                $user->password = $this->password;
            }
            $user->save();
            $user->syncRoles([$this->role]);
            Audit::record('user.saved', $user, ['before' => $before, 'after' => ['name' => $user->name, 'email' => $user->email, 'role' => $this->role], 'password_changed' => $this->password !== '']);
            $this->resetForm();
            $this->notify('Usuario y rol guardados.');
        });
    }

    public function applyFilters(): void
    {
        Gate::authorize('movements.view');
        $this->appliedFilters = MovementQuery::filters($this->filters());
        $this->resetPage();
    }

    public function filters(): array
    {
        return $this->only(['from', 'to', 'person', 'vehicle', 'device', 'card']);
    }

    private function hikcentralSyncHistory(): Collection
    {
        return Activity::inLog('smartgate')->whereIn('description', ['hikcentral.sync.completed', 'hikcentral.sync.failed'])
            ->latest('id')->limit(20)->get()
            ->map(function (Activity $attempt): array {
                $resource = $attempt->getProperty('resource');
                $failed = $attempt->description === 'hikcentral.sync.failed';
                $metrics = match ($resource) {
                    'people' => ['count' => 'Personas procesadas'],
                    'groups' => ['groups' => 'Grupos procesados', 'linked' => 'Personas vinculadas', 'deactivated' => 'Bajas aplicadas', 'removed' => 'Grupos eliminados en HikCentral'],
                    'cards' => ['assigned' => 'Tarjetas asignadas', 'skipped' => 'Omitidas', 'vehicle_tags' => 'Tags de vehículo nuevos', 'vehicle_assigned' => 'Asignados a vehículos',
                        'removed' => 'RFID eliminados en HikCentral', 'restored' => 'RFID reactivados'],
                    'photos' => ['photos' => 'Fotos guardadas'],
                    'devices' => ['devices' => 'Dispositivos en HikCentral', 'new' => 'Nuevos', 'pending' => 'Pendientes de agregar'],
                    'events' => ['events' => 'Eventos nuevos', 'doors' => 'Puertas consultadas', 'rejected' => 'Tipos rechazados por HikCentral'],
                    default => [],
                };
                $details = [];
                if ($failed) {
                    $details[] = match ($attempt->getProperty('error_type')) {
                        'TlsCertificate' => 'No se pudo validar el certificado de HikCentral. Revise el archivo CA o la huella del certificado configurada.',
                        'ConnectionException' => 'No se pudo conectar con HikCentral.',
                        'ValidationException' => 'HikCentral devolvió datos que no pasaron la validación.',
                        default => 'No se pudo completar la sincronización.',
                    };
                } else {
                    foreach ($metrics as $key => $label) {
                        $value = $attempt->getProperty($key);
                        if (is_int($value)) {
                            $details[] = "$label: $value";
                        }
                    }
                }

                return [
                    'id' => $attempt->id,
                    'date' => Settings::local($attempt->created_at),
                    'resource' => HikCentralSync::RESOURCES[$resource] ?? 'No identificado',
                    'execution' => match (true) {
                        is_int($days = $attempt->getProperty('catch_up_days')) => $days >= 7 ? 'Respaldo semanal' : 'Respaldo diario',
                        $attempt->getProperty('manual') === true => 'Manual',
                        $attempt->getProperty('manual') === false => 'Automática',
                        default => 'No registrada',
                    },
                    'state' => $failed ? 'Fallido' : 'Completado',
                    'details' => $details ?: ['Sin conteos registrados.'],
                ];
            });
    }

    public function render()
    {
        self::authorizeSection($this->section);
        $isAudit = AuditLog::includes($this->section);
        $rows = match ($this->section) {
            'people', 'inactive-people' => Person::with('group')->where('active', $this->section === 'people')
                ->when(($vehicleGroups = app(ApplyGroupStatus::class)->vehicleGroupIds()) !== [], fn ($q) => $q->where(fn ($q) => $q->whereNull('group_id')->orWhereNotIn('group_id', $vehicleGroups)))
                ->where(fn ($q) => $q->where('name', 'like', '%'.$this->search.'%')->orWhere('employee_number', 'like', '%'.$this->search.'%'))->orderBy('name')->paginate(20),
            'vehicles', 'inactive-vehicles' => Vehicle::where('active', $this->section === 'vehicles')->where('plate', 'like', '%'.$this->search.'%')->orderBy('plate')->paginate(20),
            'companies' => Company::query()->when($this->search !== '', fn ($query) => $query->whereAny(['name', 'short_name', 'location'], 'like', '%'.$this->search.'%'))
                ->orderBy('name')->orderBy('id')->paginate(20),
            'devices' => Device::with('company')->withCount('readers')->orderBy('name')->paginate(20),
            'groups', 'inactive-groups' => Group::with('parent')->withCount('people')
                ->when($this->section === 'groups', fn ($q) => $q->whereNull('removed_at'), fn ($q) => $q->whereNotNull('removed_at'))
                ->where('name', 'like', '%'.$this->search.'%')->orderBy('name')->orderBy('id')->paginate(20),
            'rfid' => RfidAssignment::with(['person', 'vehicle', 'tag'])->latest('id')->paginate(20),
            'rfid-tags' => RfidTag::whereNull('removed_at')->where('number', 'like', '%'.$this->search.'%')->latest('id')->paginate(20),
            'inactive-rfid' => RfidTag::whereNotNull('removed_at')->with(['assignments' => fn ($q) => $q->with(['person', 'vehicle'])->latest('id')])
                ->where('number', 'like', '%'.$this->search.'%')->latest('removed_at')->latest('id')->paginate(20),
            'users' => User::with('roles')->orderBy('name')->paginate(20),
            'movements' => MovementQuery::build($this->appliedFilters)->paginate(25),
            default => $isAudit ? AuditLog::query($this->section)->paginate(30) : null,
        };

        return view('livewire.workspace', [
            'rows' => $rows,
            'isAudit' => $isAudit,
            'hikcentralGroups' => $this->section === 'integrations'
                ? Group::whereNotNull('hikcentral_index_code')->whereNull('removed_at')->orderBy('name')->get(['id', 'name', 'hikcentral_index_code'])
                : collect(),
            'hikcentralDevices' => $this->section === 'devices' && Gate::allows('devices.manage')
                ? HikCentralDevice::whereNull('device_id')->whereNull('removed_at')->orderBy('name')->get()
                : collect(),
            'deviceReaders' => $this->section === 'devices' && Gate::allows('devices.manage')
                ? DeviceReader::with('device')->join('devices', 'devices.id', '=', 'device_readers.device_id')
                    ->orderBy('devices.name')->orderBy('device_readers.door_name')->orderBy('device_readers.external_id')->select('device_readers.*')->get()
                : collect(),
            'summary' => $this->section === 'summary' ? $this->summary() : null,
            'companies' => $this->section === 'devices' ? Company::orderBy('name')->get(['id', 'name', 'short_name']) : collect(),
            'recentEvents' => in_array($this->section, ['people-events', 'vehicle-events'])
                ? Movement::with(['vehicle', 'person', 'device', 'reader'])->whereNotNull($this->section === 'people-events' ? 'person_id' : 'vehicle_id')
                    ->latest('occurred_at')->latest('id')->limit(20)->get()
                : collect(),
            'hikcentralSyncStatus' => $this->section === 'integrations' ? HikCentralSync::all()->keyBy('resource') : collect(),
            'hikcentralSyncHistory' => $this->section === 'logs-hikcentral' ? $this->hikcentralSyncHistory() : collect(),
            'inactiveSummary' => $this->section === 'inactive-summary' ? $this->inactiveSummary() : [],
            'rfidTags' => $this->section === 'rfid' ? RfidTag::whereNull('removed_at')->orderBy('number')->get() : collect(),
            'interfaceHTokenActive' => $this->section === 'interfaceh'
                && DB::table('interfaceh_api_tokens')->where('id', 1)->where('active', true)->exists(),
            'people' => in_array($this->section, ['rfid', 'movements']) ? Person::orderBy('name')->get() : collect(),
            'vehicles' => in_array($this->section, ['rfid', 'movements']) ? Vehicle::orderBy('plate')->get() : collect(),
            'devices' => in_array($this->section, ['rfid', 'movements']) ? Device::orderBy('name')->get() : collect(),
            'provisionings' => $this->section === 'rfid' ? Provisioning::with(['device', 'assignment.tag'])->latest('id')->limit(100)->get() : collect(),
            'roles' => $this->section === 'users' ? Role::with('permissions')->get() : collect(),
            'timezones' => $this->section === 'timezone' ? timezone_identifiers_list() : [],
            'backups' => $this->section === 'backups' ? collect(Storage::disk('backups')->allFiles(config('backup.backup.name')))->filter(fn ($file) => str_ends_with($file, '.zip'))->sortDesc() : collect(),
        ]);
    }

    /**
     * Quick view for the configured day: active catalog sizes and today's events, broken down by the company of each device.
     */
    private function summary(): array
    {
        $start = CarbonImmutable::now(Settings::timezone())->startOfDay();
        $today = Movement::where('occurred_at', '>=', $start->utc())->where('occurred_at', '<', $start->addDay()->utc());
        $events = [];
        foreach ((clone $today)->join('devices', 'devices.id', '=', 'movements.device_id')
            ->selectRaw('devices.company_id as company_id, count(*) as total')->groupBy('devices.company_id')->get() as $row) {
            $events[$row->company_id ?? 0] = (int) $row->total;
        }
        $companies = Company::withCount('devices')->orderBy('name')->get()
            ->map(fn (Company $company) => ['name' => $company->name, 'short_name' => $company->short_name, 'devices' => $company->devices_count, 'events' => $events[$company->id] ?? 0])
            ->all();
        if (($unassigned = Device::whereNull('company_id')->count()) > 0 || isset($events[0])) {
            $companies[] = ['name' => 'Sin empresa', 'short_name' => '—', 'devices' => $unassigned, 'events' => $events[0] ?? 0];
        }

        return [
            'date' => $start->format('Y-m-d'),
            'active_people' => Person::where('active', true)->count(),
            'active_vehicles' => Vehicle::where('active', true)->count(),
            'events_today' => (clone $today)->count(),
            'companies' => $companies,
        ];
    }

    private static function authorizeSection(string $section): void
    {
        // A section listing several permissions is available with any of them.
        abort_unless(auth()->user()?->canAny((array) self::SECTIONS[$section][1]), 403);
    }

    private function inactiveSummary(): array
    {
        $summary = [];
        if (Gate::allows('people.manage')) {
            $summary['people'] = ['total' => Person::where('active', false)->count(), 'of' => Person::count()];
        }
        if (Gate::allows('vehicles.manage')) {
            $summary['vehicles'] = ['total' => Vehicle::where('active', false)->count(), 'of' => Vehicle::count()];
        }
        if (Gate::allows('rfid.manage')) {
            // A tag is inactive when no current assignment holds it.
            $inactive = RfidTag::whereDoesntHave('activeAssignment');
            $summary['rfid'] = [
                'total' => (clone $inactive)->count(),
                'of' => RfidTag::count(),
                'removed' => RfidTag::whereNotNull('removed_at')->count(),
                'revoked' => (clone $inactive)->whereNull('removed_at')->has('assignments')->count(),
                'unassigned' => (clone $inactive)->whereNull('removed_at')->doesntHave('assignments')->count(),
            ];
        }
        if (Gate::allows('integrations.manage')) {
            $summary['groups'] = ['total' => Group::whereNotNull('removed_at')->count(), 'of' => Group::count()];
        }

        return $summary;
    }

    public static function menuGroupsFor(User $user): array
    {
        return array_filter(array_map(
            fn (array $sections) => array_filter(
                $sections,
                fn (string $section) => $user->canAny((array) self::SECTIONS[$section][1]),
            ),
            self::MENU_GROUPS,
        ));
    }
}
