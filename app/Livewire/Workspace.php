<?php

namespace App\Livewire;

use App\Jobs\PollDevice;
use App\Jobs\ProvisionRfid;
use App\Jobs\RunBackup;
use App\Jobs\SyncHikCentral;
use App\Models\Area;
use App\Models\AreaReaderAssignment;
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
use App\Services\AreaOccupancy;
use App\Services\BackupArchives;
use App\Services\ExportHikCentralVehicle;
use App\Services\HikCentralClient;
use App\Services\HikCentralCompanyAssignment;
use App\Services\ImportInterfaceHDevice;
use App\Services\MovementQuery;
use App\Services\RecentAccessPassages;
use App\Services\RfidService;
use App\Support\Audit;
use App\Support\AuditLog;
use App\Support\CompanyAccess;
use App\Support\GoogleMapsLocation;
use App\Support\HikCentralEventTypes;
use App\Support\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Livewire\WithPagination;
use RuntimeException;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Throwable;

#[Layout('components.layouts.app')]
class Workspace extends Component
{
    use WithFileUploads;
    use WithPagination;

    private const ADMIN_ONLY_SECTIONS = ['integrations', 'logs-hikcentral', 'interfaceh', 'backups', 'smtp', 'timezone'];

    public const SECTIONS = [
        'summary' => ['Resumen', 'movements.view'],
        'areas' => ['Áreas', 'areas.view'],
        'areas-dashboard' => ['Dashboard por áreas', 'areas.view'],
        'people-events' => ['Eventos de personas', 'movements.view'],
        'vehicle-events' => ['Eventos de vehículos', 'movements.view'],
        'people' => ['Personal', 'people.view'],
        'vehicles' => ['Vehículos', 'vehicles.view'],
        'personal-vehicles' => ['Vehículos personales', 'vehicles.view'],
        'company-vehicles' => ['Vehículos de la empresa', 'vehicles.view'],
        'inactive-summary' => ['Resumen de inactivos', ['people.view', 'vehicles.view', 'rfid.view', 'groups.view']],
        'inactive-people' => ['Personal inactivo', 'people.view'],
        'inactive-vehicles' => ['Vehículos inactivos', 'vehicles.view'],
        'inactive-rfid' => ['RFID inactivos', 'rfid.view'],
        'inactive-groups' => ['Grupos inactivos', 'groups.view'],
        'rfid-tags' => ['RFID', 'rfid.view'],
        'rfid-tags-people' => ['RFID de personas', 'rfid.view'],
        'rfid-tags-vehicles' => ['RFID de vehículos', 'rfid.view'],
        'rfid-tags-unassigned' => ['RFID sin asignar', 'rfid.view'],
        'rfid' => ['Asignaciones RFID', 'rfid.view'],
        'companies' => ['Empresas', 'companies.view'],
        'devices' => ['Dispositivos', 'devices.view'],
        'cameras' => ['Cámaras', 'cameras.view'],
        'groups' => ['Grupos', 'groups.view'],
        'integrations' => ['HikCentral', 'integrations.view'],
        'interfaceh' => ['API interfazH', 'interfaceh.view'],
        'movements' => ['Movimientos y reportes', 'movements.view'],
        'movements-people' => ['Recorrido de personas', 'movements.view'],
        'movements-vehicles' => ['Recorrido de vehículos', 'movements.view'],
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
        'logs-hikcentral' => ['Logs de sync de HikCentral', 'integrations.view'],
        'users' => ['Usuarios y roles', ['users.view', 'roles.view']],
        'backups' => ['Respaldos', 'backups.view'],
        'smtp' => ['Correo SMTP', 'smtp.view'],
        'timezone' => ['Zona horaria', 'timezone.view'],
    ];

    public const MENU_GROUPS = [
        'Panel' => ['summary', 'areas-dashboard', 'people-events', 'vehicle-events', 'movements', 'movements-people', 'movements-vehicles'],
        'Operativos' => ['people', 'vehicles', 'personal-vehicles', 'company-vehicles', 'rfid-tags', 'rfid-tags-people', 'rfid-tags-vehicles', 'rfid-tags-unassigned', 'rfid'],
        'Administrativos' => ['companies', 'areas', 'devices', 'cameras', 'groups', 'users'],
        'Configuración' => ['backups', 'smtp', 'timezone', 'integrations', 'interfaceh'],
        'Logs' => ['logs-hikcentral'],
        'Auditorías' => ['audit', 'audit-logins', 'audit-people', 'audit-vehicles', 'audit-companies', 'audit-devices', 'audit-groups', 'audit-rfid-tags', 'audit-rfid', 'audit-users', 'audit-roles'],
        'Inactivos' => ['inactive-summary', 'inactive-people', 'inactive-vehicles', 'inactive-rfid', 'inactive-groups'],
    ];

    public const MENU_ICONS = [
        'summary' => 'M4 4h7v7H4zm9 0h7v7h-7zM4 13h7v7H4zm9 0h7v7h-7z',
        'areas' => 'M3 3h18v18H3zM3 10h10V3m0 7v11m0-5h8',
        'areas-dashboard' => 'M3 3v18h18M8 17v-6m5 6V7m5 10v-9',
        'people-events' => 'M12 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm-7 10v-2a4 4 0 0 1 4-4h6a4 4 0 0 1 4 4v2M3 15h3m12 0h3',
        'vehicle-events' => 'M5 13h14l-2-5H7l-2 5Zm0 0v4h14v-4M7 17v2m10-2v2M2 10h3m14 0h3',
        'people' => 'M16 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2m6-10a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm6-7.5a4 4 0 0 1 0 7.75M20 21v-2a4 4 0 0 0-3-3.87',
        'vehicles' => 'M3 13h18l-2-6H5l-2 6Zm0 0v5h18v-5M6 18v2m12-2v2M6 13v-2m12 2v-2',
        'personal-vehicles' => 'M3 13h18l-2-6H5l-2 6Zm0 0v5h18v-5M6 18v2m12-2v2M6 13v-2m12 2v-2',
        'company-vehicles' => 'M3 13h18l-2-6H5l-2 6Zm0 0v5h18v-5M6 18v2m12-2v2M6 13v-2m12 2v-2',
        'inactive-summary' => 'M4 20V10m6 10V4m6 16v-7m4 7H2',
        'inactive-people' => 'M16 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2m6-10a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm8-6 4 4m0-4-4 4',
        'inactive-vehicles' => 'M3 13h18l-2-6H5l-2 6Zm0 0v5h18v-5M6 18v2m12-2v2M9 10h6',
        'inactive-rfid' => 'M3 5h18v14H3zM6 9h5m-5 4h3m7-3 4 4m0-4-4 4',
        'inactive-groups' => 'M9 3h6v5H9zM3 16h6v5H3zm12 0h6v5h-6zM12 8v4m-6 4v-4h12v4M2 2l20 20',
        'rfid' => 'M12 3 5 6v5c0 4.5 2.9 8.5 7 10 4.1-1.5 7-5.5 7-10V6l-7-3Zm-3 9h6m-3-3v6',
        'rfid-tags' => 'M3 5h18v14H3zM6 9h5m-5 4h3m6-4a4 4 0 0 1 0 6m3-8a7 7 0 0 1 0 10',
        'companies' => 'M3 21h18M5 21V3h10v18m0-12h4v12M9 7h2m-2 4h2m-2 4h2',
        'devices' => 'M4 4h16v13H4zM8 21h8m-4-4v4m-5-13h8m-8 4h5',
        'cameras' => 'M3 7h4l2-3h6l2 3h4v13H3zm9 10a4 4 0 1 0 0-8 4 4 0 0 0 0 8Z',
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

    public array $companyHikcentralGroupIds = [];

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

    public string $vehicleEconomicNumber = '';

    public string $vehicleYear = '';

    public string $vehicleOwnership = '';

    public string $vehicleRfidId = '';

    #[Locked]
    public string $currentVehicleRfidNumber = '';

    public string $description = '';

    public ?TemporaryUploadedFile $vehiclePhoto = null;

    public string $currentVehiclePhotoPath = '';

    public string $personId = '';

    public string $personSearch = '';

    public string $vehicleId = '';

    public array $deviceIds = [];

    public string $model = '';

    public string $baseUrl = '';

    public string $username = '';

    public string $password = '';

    public string $location = '';

    public string $direction = 'unknown';

    public string $companyId = '';

    public string $personCompanyId = '';

    #[Locked]
    public bool $personCompanyManaged = false;

    public string $vehicleCompanyId = '';

    public string $vehicleResponsibleId = '';

    public string $rfidCompanyId = '';

    /** Company chosen per pending HikCentral device when more than one company exists. */
    public array $pendingCompany = [];

    public bool $readEnabled = false;

    public bool $writeEnabled = false;

    public string $email = '';

    public string $role = 'Operador';

    public ?int $editingRoleId = null;

    public string $roleName = '';

    public array $rolePermissions = [];

    public array $roleCompanyIds = [];

    public bool $showRoleEditor = false;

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

    public string $hikcentralUserId = '';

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
        $this->hikcentralUserId = (string) Settings::get('hikcentral_user_id', $defaults['user_id'] ?? '');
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
        Gate::authorize('integrations.configure');
        Gate::authorize('settings.integration');
        self::authorizeAdministrator();
        $current = Settings::hikcentral();
        $this->hikcentralUrl = rtrim(trim($this->hikcentralUrl), '/');
        $this->hikcentralCaBundle = trim($this->hikcentralCaBundle);
        $this->hikcentralTlsPin = trim($this->hikcentralTlsPin);
        $this->hikcentralUserId = trim($this->hikcentralUserId);
        $this->validate([
            'hikcentralUrl' => ['required', 'url:https', 'max:255'],
            'hikcentralKey' => [Rule::requiredIf(! $current['key']), 'nullable', 'string', 'max:255', 'regex:/^[\x21-\x7E]+$/'],
            'hikcentralSecret' => [Rule::requiredIf(! $current['secret']), 'nullable', 'string', 'max:255'],
            'hikcentralUserId' => ['nullable', 'string', 'max:255', 'not_regex:/[\x00-\x1F\x7F]/'],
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
                'hikcentral_user_id' => $this->hikcentralUserId !== '' ? $this->hikcentralUserId : null,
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
        Gate::authorize('integrations.configure');
        Gate::authorize('settings.integration');
        self::authorizeAdministrator();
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
        $this->smtpTestTo = auth()->user()->isHiddenFromInterface() ? '' : auth()->user()->email;
    }

    public function saveSmtp(): void
    {
        Gate::authorize('smtp.edit');
        self::authorizeAdministrator();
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
        Gate::authorize('smtp.test');
        self::authorizeAdministrator();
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
        Gate::authorize('timezone.edit');
        self::authorizeAdministrator();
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

    public function updatedPersonSearch(): void
    {
        $this->personId = '';
    }

    public function resetForm(): void
    {
        $this->reset(['editingId', 'name', 'companyShortName', 'companyHikcentralGroupIds', 'number', 'department', 'active', 'plate', 'vehicleBrand', 'vehicleModel', 'vehicleVersion', 'vehicleColor', 'vehicleEconomicNumber', 'vehicleYear', 'vehicleOwnership', 'vehicleRfidId', 'currentVehicleRfidNumber', 'description', 'vehiclePhoto', 'currentVehiclePhotoPath', 'personId', 'personSearch', 'vehicleId', 'deviceIds', 'model', 'baseUrl', 'username', 'password', 'location', 'direction', 'companyId', 'personCompanyId', 'personCompanyManaged', 'vehicleCompanyId', 'vehicleResponsibleId', 'rfidCompanyId', 'readEnabled', 'writeEnabled', 'email', 'role']);
        $this->resetValidation();
    }

    public function createCompany(): void
    {
        Gate::authorize('companies.create');
        abort_unless(auth()->user()->hasRole('Administrador'), 403);
        $this->resetForm();
        $this->showCompanyModal = true;
    }

    public function editCompany(int $id): void
    {
        Gate::authorize('companies.edit');
        $company = app(CompanyAccess::class)->constrain(Company::query(), 'companies.id', auth()->user())->findOrFail($id);
        $this->resetForm();
        $this->editingId = $company->id;
        $this->name = $company->name;
        $this->companyShortName = $company->short_name;
        $this->companyHikcentralGroupIds = auth()->user()->hasRole('Administrador')
            ? $company->hikcentralGroups()->pluck('groups.id')->map(fn ($id) => (string) $id)->all() : [];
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
        Gate::authorize($this->editingId === null ? 'companies.create' : 'companies.edit');
        if ($this->editingId === null) {
            abort_unless(auth()->user()->hasRole('Administrador'), 403);
        }
        abort_if(! auth()->user()->hasRole('Administrador') && $this->companyHikcentralGroupIds !== [], 403);
        $this->name = trim($this->name);
        $this->companyShortName = trim($this->companyShortName);
        $this->location = trim($this->location);
        $rules = [
            'name' => 'required|string|max:255',
            'companyShortName' => 'required|string|max:255',
            'location' => 'nullable|string|max:'.GoogleMapsLocation::MAX_URL_LENGTH,
        ];
        if (auth()->user()->hasRole('Administrador')) {
            $rules['companyHikcentralGroupIds'] = ['array'];
            $rules['companyHikcentralGroupIds.*'] = [
                'integer', 'distinct',
                Rule::exists('groups', 'id')->whereNotNull('hikcentral_index_code'),
                Rule::unique('company_hikcentral_group', 'group_id')->ignore($this->editingId, 'company_id'),
            ];
        }
        $values = $this->validate($rules, attributes: ['companyShortName' => 'nombre corto', 'location' => 'ubicación', 'companyHikcentralGroupIds.*' => 'grupo de HikCentral']);

        $location = $values['location'] ?? '';
        if ($location !== '' && GoogleMapsLocation::url($location) === null) {
            $this->addError('location', 'Ingrese una dirección, coordenadas válidas o un enlace HTTPS de Google Maps. Si el enlace es demasiado largo, use Compartir → Copiar enlace.');

            return;
        }

        DB::transaction(function () use ($values, $location): void {
            $company = $this->editingId === null
                ? new Company
                : app(CompanyAccess::class)->constrain(Company::lockForUpdate(), 'companies.id', auth()->user())->findOrFail($this->editingId);
            $oldGroups = $company->exists ? $company->hikcentralGroups()->get() : collect();
            $newGroups = auth()->user()->hasRole('Administrador')
                ? Group::whereIn('id', $values['companyHikcentralGroupIds'])->orderBy('id')->lockForUpdate()->get() : $oldGroups;
            if (auth()->user()->hasRole('Administrador') && DB::table('company_hikcentral_group')
                ->whereIn('group_id', $newGroups->modelKeys())
                ->when($company->exists, fn ($query) => $query->where('company_id', '!=', $company->id))
                ->lockForUpdate()->first()) {
                throw ValidationException::withMessages(['companyHikcentralGroupIds' => 'Un grupo seleccionado ya pertenece a otra empresa.']);
            }
            if ($newGroups->contains(fn (Group $group) => $group->removed_at !== null && ! $oldGroups->contains('id', $group->id))) {
                throw ValidationException::withMessages(['companyHikcentralGroupIds' => 'Seleccione únicamente grupos de HikCentral vigentes.']);
            }
            $company->fill([
                'name' => $values['name'],
                'short_name' => $values['companyShortName'],
                'location' => $location === '' ? null : $location,
            ]);
            $company->save();
            if (auth()->user()->hasRole('Administrador')) {
                $changed = $company->hikcentralGroups()->sync($newGroups->modelKeys());
                $assignments = app(HikCentralCompanyAssignment::class);
                $oldGroups->whereIn('id', $changed['detached'])->each(fn (Group $group) => $assignments->reconcile($group->hikcentral_index_code));
                $newGroups->whereIn('id', $changed['attached'])->each(fn (Group $group) => $assignments->reconcile($group->hikcentral_index_code));
                if ($changed['attached'] !== [] || $changed['detached'] !== []) {
                    Audit::record('hikcentral.company_groups.updated', $company, [
                        'before' => ['group_ids' => $oldGroups->pluck('id')->all()],
                        'after' => ['group_ids' => $newGroups->pluck('id')->all()],
                    ]);
                }
            }
        });

        $this->closeCompanyModal();
        $this->notify('Empresa guardada.');
    }

    public function deleteCompany(int $id): void
    {
        Gate::authorize('companies.delete');
        abort_unless(auth()->user()->hasRole('Administrador'), 403);
        $deleted = DB::transaction(function () use ($id): bool {
            $company = app(CompanyAccess::class)->constrain(Company::lockForUpdate(), 'companies.id', auth()->user())->findOrFail($id);
            if (AreaReaderAssignment::where('company_id', $company->id)->exists()) {
                return false;
            }
            $groupCodes = $company->hikcentralGroups()->pluck('hikcentral_index_code');
            $company->delete();
            $groupCodes->each(fn ($code) => app(HikCentralCompanyAssignment::class)->reconcile($code));

            return true;
        });
        if (! $deleted) {
            $this->addError('company', 'No se puede eliminar una empresa con historial de lectores asignados a áreas.');

            return;
        }
        $this->resetPage();
        $this->notify('Empresa eliminada.');
    }

    public function createPerson(): void
    {
        Gate::authorize('people.create');
        $this->resetForm();
        $companyIds = app(CompanyAccess::class)->companyIds(auth()->user());
        $this->personCompanyId = $companyIds !== null && count($companyIds) === 1 ? (string) $companyIds[0] : '';
        $this->showPersonModal = true;
    }

    public function editPerson(int $id): void
    {
        Gate::authorize('people.edit');
        $this->resetForm();
        $person = app(CompanyAccess::class)->constrain(Person::query(), 'people.company_id', auth()->user())->findOrFail($id);
        $this->editingId = $id;
        $this->name = $person->name;
        $this->number = $person->employee_number;
        $this->department = $person->department ?? '';
        $this->active = $person->active;
        $this->personCompanyId = (string) ($person->company_id ?? '');
        $this->personCompanyManaged = $person->company_from_hikcentral;
        $this->showPersonModal = true;
    }

    public function closePersonModal(): void
    {
        $this->showPersonModal = false;
        $this->resetForm();
    }

    public function savePerson(): void
    {
        Gate::authorize($this->editingId === null ? 'people.create' : 'people.edit');
        $companyIds = app(CompanyAccess::class)->companyIds(auth()->user());
        $companyRules = ['nullable', 'integer', 'exists:companies,id'];
        if ($companyIds !== null) {
            $companyRules = ['required', 'integer', 'exists:companies,id', Rule::in($companyIds)];
        }
        $this->validate([
            'name' => 'required|string|max:255',
            'number' => ['required', 'regex:/^[a-zA-Z0-9_-]{1,32}$/', Rule::unique('people', 'employee_number')->ignore($this->editingId)],
            'department' => 'nullable|string|max:255',
            'active' => 'required|boolean',
            'personCompanyId' => $companyRules,
        ]);
        DB::transaction(function () {
            $person = $this->editingId
                ? app(CompanyAccess::class)->constrain(Person::lockForUpdate(), 'people.company_id', auth()->user())->findOrFail($this->editingId)
                : new Person;
            if ($person->exists && $person->company_from_hikcentral && (string) $person->company_id !== $this->personCompanyId) {
                $this->addError('personCompanyId', 'La empresa se determina por el grupo de HikCentral.');

                return;
            }
            if (($person->exists ? $person->active : true) !== $this->active) {
                Gate::authorize($this->active ? 'people.reactivate' : 'people.deactivate');
            }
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
            $person->fill([
                'name' => $this->name,
                'employee_number' => $this->number,
                'department' => $this->department,
                'active' => $this->active,
                'company_id' => $this->personCompanyId !== '' ? (int) $this->personCompanyId : null,
            ])->save();
            $this->resetForm();
            $this->showPersonModal = false;
            $this->notify('Personal guardado.');
        });
    }

    public function setPersonActive(int $id, bool $active): void
    {
        Gate::authorize($active ? 'people.reactivate' : 'people.deactivate');
        $updated = DB::transaction(function () use ($id, $active): bool {
            $person = app(CompanyAccess::class)->constrain(Person::lockForUpdate(), 'people.company_id', auth()->user())->findOrFail($id);
            if (! $active && ($person->assignments()->whereNull('revoked_at')->exists()
                || Provisioning::whereHas('assignment', fn ($q) => $q->where('person_id', $person->id))
                    ->where('operation', 'delete')->where('status', '!=', 'applied')->exists())) {
                $this->addError('person', 'Revoque primero los RFID activos y espere su confirmación en los equipos.');

                return false;
            }
            $person->update(['active' => $active]);

            return true;
        });
        if ($updated) {
            $this->resetPage();
            $this->notify($active ? 'Persona reactivada.' : 'Persona desactivada.');
        }
    }

    public function editVehicle(int $id): void
    {
        Gate::authorize('vehicles.edit');
        $this->resetForm();
        $vehicle = app(CompanyAccess::class)->constrainVehicles(Vehicle::query(), auth()->user())->findOrFail($id);
        $this->editingId = $id;
        $this->plate = $vehicle->plate;
        $this->vehicleBrand = $vehicle->brand ?? '';
        $this->vehicleModel = $vehicle->model ?? '';
        $this->vehicleVersion = $vehicle->version ?? '';
        $this->vehicleColor = $vehicle->color ?? '';
        $this->vehicleEconomicNumber = $vehicle->economic_number ?? '';
        $this->vehicleYear = (string) ($vehicle->year ?? '');
        $this->vehicleOwnership = $vehicle->ownership ?? '';
        $this->currentVehicleRfidNumber = $vehicle->hikcentralRfidTag?->number ?? '';
        $this->vehicleCompanyId = (string) ($vehicle->company_id ?? '');
        if ($vehicle->isPersonal()) {
            $responsibles = $vehicle->assignments()->whereNull('revoked_at')->whereNotNull('person_id')
                ->whereHas('person', fn ($query) => app(CompanyAccess::class)->constrain($query, 'people.company_id', auth()->user()))
                ->pluck('person_id')->unique();
            $this->vehicleResponsibleId = $responsibles->count() === 1 ? (string) $responsibles->first() : '';
        }
        $this->active = $vehicle->active;
        $this->currentVehiclePhotoPath = $vehicle->photo_path ?? '';
        $this->showVehicleModal = true;
    }

    public function createVehicle(): void
    {
        Gate::authorize('vehicles.create');
        $this->resetForm();
        $companyIds = app(CompanyAccess::class)->companyIds(auth()->user());
        $this->vehicleCompanyId = $companyIds !== null && count($companyIds) === 1 ? (string) $companyIds[0] : '';
        $this->showVehicleModal = true;
    }

    public function updatedVehicleOwnership(): void
    {
        if ($this->vehicleOwnership === 'company') {
            $this->vehicleResponsibleId = '';
            $companyIds = app(CompanyAccess::class)->companyIds(auth()->user());
            $this->vehicleCompanyId = $companyIds !== null && count($companyIds) === 1 ? (string) $companyIds[0] : '';
        } else {
            $this->vehicleCompanyId = '';
        }
    }

    public function closeVehicleModal(): void
    {
        $this->showVehicleModal = false;
        $this->resetForm();
    }

    public function deleteVehicle(int $id): void
    {
        Gate::authorize('vehicles.delete');
        $this->resetErrorBag('vehicle');
        $deleted = DB::transaction(function () use ($id): bool {
            $access = app(CompanyAccess::class);
            $user = auth()->user();
            $vehicle = $access->constrainVehicles(Vehicle::lockForUpdate(), $user)->findOrFail($id);
            $assignments = $vehicle->assignments()->whereNull('revoked_at')->lockForUpdate()->get();
            $visible = $access->constrainAssignments(RfidAssignment::query(), $user)
                ->whereIn('id', $assignments->modelKeys())->count();
            if ($visible !== $assignments->count()) {
                return false;
            }
            foreach ($assignments as $assignment) {
                app(RfidService::class)->revoke($assignment->id);
            }
            if ($vehicle->hikcentral_rfid_tag_id !== null) {
                $vehicle->update(['hikcentral_rfid_tag_id' => null]);
            }
            $vehicle->delete();
            Audit::record('deleted', $vehicle, ['before' => $vehicle->attributesToArray()]);

            return true;
        });
        if (! $deleted) {
            $this->addError('vehicle', 'No se puede eliminar el vehículo porque tiene asignaciones RFID de otra empresa.');

            return;
        }
        if ($this->editingId === $id) {
            $this->closeVehicleModal();
        }
        $this->resetPage();
        $this->notify('Vehículo eliminado de SmartGate; las revocaciones en equipos se procesan en cola.');
    }

    public function setVehicleActive(int $id, bool $active): void
    {
        Gate::authorize($active ? 'vehicles.reactivate' : 'vehicles.deactivate');
        DB::transaction(function () use ($id, $active): void {
            $vehicle = app(CompanyAccess::class)->constrainVehicles(Vehicle::lockForUpdate(), auth()->user())->findOrFail($id);
            $vehicle->update(['active' => $active]);
        });
        $this->resetPage();
        $this->notify($active ? 'Vehículo reactivado.' : 'Vehículo desactivado.');
    }

    public function saveVehicle(): void
    {
        Gate::authorize($this->editingId === null ? 'vehicles.create' : 'vehicles.edit');
        $companyIds = app(CompanyAccess::class)->companyIds(auth()->user());
        $this->plate = mb_strtoupper(trim($this->plate));
        $this->vehicleEconomicNumber = trim($this->vehicleEconomicNumber);
        $this->vehicleYear = trim($this->vehicleYear);
        $this->validate([
            'plate' => ['required', 'string', 'max:32', Rule::unique('vehicles')->ignore($this->editingId)],
            'vehicleBrand' => 'required|string|max:100',
            'vehicleModel' => 'required|string|max:100',
            'vehicleVersion' => 'required|string|max:100',
            'vehicleColor' => 'required|string|max:64',
            'vehicleEconomicNumber' => 'nullable|string|max:100',
            'vehicleYear' => 'nullable|integer|between:1000,9999',
            'vehicleOwnership' => ['required', Rule::in(array_keys(Vehicle::OWNERSHIP_TYPES))],
            'vehicleRfidId' => [Rule::requiredIf($this->editingId === null), 'nullable', 'integer', 'exists:rfid_tags,id'],
            'vehicleResponsibleId' => ['nullable', 'integer', 'prohibited_unless:vehicleOwnership,personal'],
            'vehicleCompanyId' => [
                Rule::requiredIf($this->vehicleOwnership === 'company'),
                'nullable',
                'integer',
                'exists:companies,id',
                'prohibited_unless:vehicleOwnership,company',
                ...($companyIds === null ? [] : [Rule::in($companyIds)]),
            ],
            'active' => 'required|boolean',
            'vehiclePhoto' => 'nullable|image|mimes:jpeg,png,webp|max:5120',
        ]);
        $vehicle = $this->editingId
            ? app(CompanyAccess::class)->constrainVehicles(Vehicle::query(), auth()->user())->findOrFail($this->editingId)
            : new Vehicle;
        $previousPhotoPath = $vehicle->photo_path;
        $newPhotoPath = $this->vehiclePhoto?->store('vehicles', 'local');
        if ($this->vehiclePhoto && $newPhotoPath === false) {
            throw new RuntimeException('No se pudo guardar la fotografía del vehículo.');
        }
        try {
            DB::transaction(function () use ($vehicle, $newPhotoPath) {
                if ($vehicle->exists) {
                    $vehicle = app(CompanyAccess::class)->constrainVehicles(Vehicle::lockForUpdate(), auth()->user())->findOrFail($vehicle->id);
                }
                if (($vehicle->exists ? $vehicle->active : true) !== $this->active) {
                    Gate::authorize($this->active ? 'vehicles.reactivate' : 'vehicles.deactivate');
                }
                $vehicle->fill([
                    'plate' => $this->plate,
                    'brand' => $this->vehicleBrand,
                    'model' => $this->vehicleModel,
                    'version' => $this->vehicleVersion,
                    'color' => $this->vehicleColor,
                    'economic_number' => $this->vehicleEconomicNumber !== '' ? $this->vehicleEconomicNumber : null,
                    'year' => $this->vehicleYear !== '' ? (int) $this->vehicleYear : null,
                    'ownership' => $this->vehicleOwnership,
                    'company_id' => $this->vehicleOwnership === 'company' && $this->vehicleCompanyId !== '' ? (int) $this->vehicleCompanyId : null,
                    'active' => $this->active,
                    'description' => implode(' · ', [$this->vehicleBrand, $this->vehicleModel, $this->vehicleVersion, $this->vehicleColor]),
                    'photo_path' => $newPhotoPath ?: $vehicle->photo_path,
                ]);
                if (! $vehicle->exists) {
                    $tag = app(CompanyAccess::class)->constrainRfidTags(RfidTag::query(), auth()->user())
                        ->available()->whereKey($this->vehicleRfidId)->lockForUpdate()->first();
                    if (! $tag) {
                        throw ValidationException::withMessages(['vehicleRfidId' => 'Seleccione un RFID disponible de una empresa autorizada.']);
                    }
                    if ($vehicle->isCompany() && $tag->company_id !== null && $tag->company_id !== $vehicle->company_id) {
                        throw ValidationException::withMessages(['vehicleRfidId' => 'El RFID pertenece a otra empresa.']);
                    }
                    $vehicle->hikcentral_rfid_tag_id = $tag->id;
                    $vehicle->hikcentral_person_id = app(ExportHikCentralVehicle::class)->create($vehicle, $tag);
                }
                $vehicle->save();
                if ($this->editingId !== null && $this->vehicleResponsibleId !== '') {
                    app(RfidService::class)->setVehicleResponsible($vehicle, (int) $this->vehicleResponsibleId, auth()->user());
                }
                if (isset($tag)) {
                    app(RfidService::class)->assignHikCentralVehicleTag($tag->number, $vehicle, auth()->user());
                }
            });
        } catch (Throwable $exception) {
            if ($newPhotoPath && ! Storage::disk('local')->delete($newPhotoPath)) {
                throw new RuntimeException('No se pudo limpiar la fotografía después de fallar el registro del vehículo.', previous: $exception);
            }
            if ($exception instanceof ValidationException && isset($exception->errors()['hikcentral'])) {
                Audit::record('hikcentral.vehicle.failed');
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
        Gate::authorize('rfid.create');
        $this->resetForm();
        $companyIds = app(CompanyAccess::class)->companyIds(auth()->user());
        $this->rfidCompanyId = $companyIds !== null && count($companyIds) === 1 ? (string) $companyIds[0] : '';
        $this->showRfidModal = true;
    }

    public function closeRfidModal(): void
    {
        $this->showRfidModal = false;
        $this->resetForm();
    }

    public function saveRfid(): void
    {
        Gate::authorize('rfid.create');
        $companyIds = app(CompanyAccess::class)->companyIds(auth()->user());
        $companyRules = ['nullable', 'integer', 'exists:companies,id'];
        if ($companyIds !== null) {
            $companyRules = ['required', 'integer', 'exists:companies,id', Rule::in($companyIds)];
        }
        $this->validate([
            'number' => ['required', 'regex:/^[0-9]{1,32}$/', Rule::unique('rfid_tags', 'number')],
            'rfidCompanyId' => $companyRules,
        ]);
        RfidTag::create([
            'number' => $this->number,
            'company_id' => $this->rfidCompanyId !== '' ? (int) $this->rfidCompanyId : null,
        ]);
        $this->closeRfidModal();
        $this->notify('RFID registrado.');
    }

    public function createAssignment(): void
    {
        Gate::authorize('rfid.assign');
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
        Gate::authorize('rfid.assign');
        $this->validate([
            'number' => ['required', 'regex:/^[0-9]{1,32}$/', Rule::exists('rfid_tags', 'number')],
            'personId' => 'nullable|integer|exists:people,id',
            'vehicleId' => 'nullable|integer|exists:vehicles,id',
            'deviceIds' => 'array',
            'deviceIds.*' => 'integer|distinct|exists:devices,id',
        ]);
        $access = app(CompanyAccess::class);
        $user = auth()->user();
        if (! $user->hasRole('Administrador') && ! $access->constrainRfidTags(RfidTag::query(), $user)->where('number', $this->number)->exists()) {
            $this->addError('number', 'No tiene acceso al RFID seleccionado.');

            return;
        }
        if ($this->personId !== '' && ! $access->constrain(Person::query(), 'people.company_id', $user)->whereKey($this->personId)->exists()) {
            $this->addError('personId', 'No tiene acceso a la persona seleccionada.');

            return;
        }
        if ($this->vehicleId !== '' && ! $access->constrainVehicles(Vehicle::query(), $user)->whereKey($this->vehicleId)->exists()) {
            $this->addError('vehicleId', 'No tiene acceso al vehículo seleccionado.');

            return;
        }
        if ($this->deviceIds !== [] && Device::whereIn('id', $this->deviceIds)
            ->whereNotIn('id', $access->constrain(Device::query(), 'devices.company_id', $user)->select('devices.id'))
            ->exists()) {
            $this->addError('deviceIds', 'No tiene acceso a uno o más dispositivos seleccionados.');

            return;
        }
        $service->assign($this->number, $this->personId ? (int) $this->personId : null, $this->vehicleId ? (int) $this->vehicleId : null, $this->deviceIds, auth()->user(), requireAvailableVehicle: true);
        $this->closeAssignmentModal();
        $this->notify('RFID asignado localmente. Verifique la confirmación de cada dispositivo.');
    }

    public function revoke(int $id, RfidService $service): void
    {
        Gate::authorize('rfid.revoke');
        abort_unless(app(CompanyAccess::class)->constrainAssignments(RfidAssignment::query(), auth()->user())->whereKey($id)->exists(), 404);
        $service->revoke($id);
        $this->notify('Revocación local registrada. Las bajas remotas quedan en cola.');
    }

    public function editDevice(int $id): void
    {
        Gate::authorize('devices.edit');
        $this->resetForm();
        $device = app(CompanyAccess::class)->constrain(Device::query(), 'devices.company_id', auth()->user())->findOrFail($id);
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
        Gate::authorize('devices.edit');
        if (! array_key_exists($direction, DeviceReader::DIRECTIONS)) {
            $this->addError('readerDirection', 'Seleccione un sentido válido.');

            return;
        }
        DB::transaction(function () use ($id, $direction): void {
            $reader = DeviceReader::with('device')->whereHas('device', fn ($query) => app(CompanyAccess::class)
                ->constrain($query, 'devices.company_id', auth()->user()))->lockForUpdate()->findOrFail($id);
            $reader->update(['direction' => $direction]);
            // Movement direction is derived from the reader, so recorded movements follow the correction.
            Movement::where('device_reader_id', $reader->id)->update(['direction' => DeviceReader::directionFor($reader->device, $reader)]);
        });
        $this->notify('Sentido del lector actualizado.');
    }

    public function setReaderPair(int $id, string $pairedId): void
    {
        Gate::authorize('devices.edit');
        $this->resetErrorBag('readerPair');
        if ($pairedId !== '' && (! ctype_digit($pairedId) || (int) $pairedId < 1 || (int) $pairedId === $id)) {
            $this->addError('readerPair', 'Seleccione otro lector del mismo equipo.');

            return;
        }
        $updated = DB::transaction(function () use ($id, $pairedId): bool {
            $reader = DeviceReader::whereHas('device', fn ($query) => app(CompanyAccess::class)
                ->constrain($query, 'devices.company_id', auth()->user()))->findOrFail($id);
            $readers = DeviceReader::where('device_id', $reader->device_id)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $reader = $readers->get($id);
            if (! $reader) {
                abort(404);
            }
            $partner = $pairedId !== '' ? $readers->get((int) $pairedId) : null;
            if ($pairedId !== '' && (! $partner || ($partner->paired_reader_id !== null && (int) $partner->paired_reader_id !== $id))) {
                return false;
            }
            if ((int) $reader->paired_reader_id === (int) $pairedId) {
                return true;
            }
            if ($reader->paired_reader_id !== null) {
                $previous = $readers->get($reader->paired_reader_id);
                if (! $previous || (int) $previous->paired_reader_id !== $id) {
                    throw new RuntimeException('La pareja de lectores registrada es inconsistente.');
                }
                $previous->update(['paired_reader_id' => null]);
                $reader->update(['paired_reader_id' => null]);
            }
            if ($partner) {
                $reader->update(['paired_reader_id' => $partner->id]);
                $partner->update(['paired_reader_id' => $reader->id]);
            }

            return true;
        });
        if (! $updated) {
            $this->addError('readerPair', 'Seleccione un lector disponible del mismo equipo.');

            return;
        }
        $this->notify('Pareja de lectores actualizada.');
    }

    public function addHikcentralDevice(int $id): void
    {
        Gate::authorize('devices.create');
        abort_unless(auth()->user()->hasRole('Administrador'), 403);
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
        if (Gate::allows('devices.edit')) {
            $this->editDevice($device->id);
        }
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
     * @param  list<int>|null  $companyIds
     */
    private function defaultCompanyId(?array $companyIds): ?int
    {
        if ($companyIds !== null) {
            return count($companyIds) === 1 ? $companyIds[0] : null;
        }

        return Company::onlyOne()?->id;
    }

    /**
     * Removes a device that never recorded evidence. Its HikCentral catalog entry becomes pending again.
     */
    public function deleteDevice(int $id): void
    {
        Gate::authorize('devices.delete');
        $deleted = DB::transaction(function () use ($id): bool {
            $device = app(CompanyAccess::class)->constrain(Device::lockForUpdate(), 'devices.company_id', auth()->user())->findOrFail($id);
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
        Gate::authorize($this->editingId === null ? 'devices.create' : 'devices.edit');
        $access = app(CompanyAccess::class);
        $companyIds = $access->companyIds(auth()->user());
        $device = $this->editingId ? $access->constrain(Device::query(), 'devices.company_id', auth()->user())->findOrFail($this->editingId) : null;
        foreach (['readEnabled' => 'read_enabled', 'writeEnabled' => 'write_enabled'] as $property => $field) {
            if (($device?->$field ?? false) !== $this->$property) {
                Gate::authorize($this->$property ? 'devices.reactivate' : 'devices.deactivate');
            }
        }
        $companyRules = [
            Rule::requiredIf(fn () => ($companyIds === null ? Company::query()->limit(2)->count() : count($companyIds)) >= 2),
            'nullable',
            'integer',
            'exists:companies,id',
            ...($companyIds === null ? [] : [Rule::in($companyIds)]),
        ];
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
                'companyId' => $companyRules,
            ], attributes: ['companyId' => 'empresa']);
            $companyId = ($values['companyId'] ?? '') !== '' ? (int) $values['companyId'] : $this->defaultCompanyId($companyIds);
            DB::transaction(fn () => $access->constrain(Device::lockForUpdate(), 'devices.company_id', auth()->user())->findOrFail($device->id)->update(['company_id' => $companyId]));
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
            'companyId' => $companyRules,
        ], attributes: ['companyId' => 'empresa']);
        $parts = parse_url($this->baseUrl);
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || ! in_array($parts['path'] ?? '', ['', '/'], true)) {
            $this->addError('baseUrl', 'Use solamente esquema, host y puerto, sin credenciales ni ruta.');

            return;
        }
        DB::transaction(function () {
            $device = $this->editingId
                ? app(CompanyAccess::class)->constrain(Device::lockForUpdate(), 'devices.company_id', auth()->user())->findOrFail($this->editingId)
                : new Device;
            foreach (['readEnabled' => 'read_enabled', 'writeEnabled' => 'write_enabled'] as $property => $field) {
                if (($device->$field ?? false) !== $this->$property) {
                    Gate::authorize($this->$property ? 'devices.reactivate' : 'devices.deactivate');
                }
            }
            if ($device->exists && $device->base_url !== null && $device->base_url !== $this->baseUrl) {
                $this->addError('baseUrl', 'La dirección identifica al equipo y no se puede cambiar. Registre otro dispositivo.');

                return;
            }
            $values = [
                'name' => $this->name, 'model' => $this->model, 'base_url' => $this->baseUrl,
                'username' => $this->username, 'location' => $this->location, 'direction' => $this->direction,
                'company_id' => $this->companyId !== '' ? (int) $this->companyId : $this->defaultCompanyId(app(CompanyAccess::class)->companyIds(auth()->user())),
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

    public function setDeviceEnabled(int $id, string $field, bool $enabled): void
    {
        Gate::authorize($enabled ? 'devices.reactivate' : 'devices.deactivate');
        abort_unless(in_array($field, ['read_enabled', 'write_enabled'], true), 422);
        $updated = DB::transaction(function () use ($id, $field, $enabled): bool {
            $device = app(CompanyAccess::class)->constrain(Device::lockForUpdate(), 'devices.company_id', auth()->user())->findOrFail($id);
            if ($enabled && (! $device->base_url || ! $device->username || ! $device->password || ! $device->location)) {
                $this->addError('device', 'Complete la conexión ISAPI y la ubicación antes de habilitar el dispositivo.');

                return false;
            }
            $device->update([$field => $enabled]);

            return true;
        });
        if ($updated) {
            $this->notify('Estado del dispositivo actualizado.');
        }
    }

    public function poll(int $id): void
    {
        Gate::authorize('devices.poll');
        $device = app(CompanyAccess::class)->constrain(Device::query(), 'devices.company_id', auth()->user())->findOrFail($id);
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
        Gate::authorize('rfid.retry');
        $item = Provisioning::with('device')->whereHas('assignment', fn ($query) => app(CompanyAccess::class)
            ->constrainAssignments($query, auth()->user()))
            ->whereHas('device', fn ($query) => app(CompanyAccess::class)
                ->constrain($query, 'devices.company_id', auth()->user()))
            ->findOrFail($id);
        abort_unless($item->status === 'failed', 422);
        Audit::record('device.rfid.retry', $item);
        ProvisionRfid::dispatch($id);
        $this->notify('Reintento solicitado.');
    }

    public function saveHikcentralSync(): void
    {
        Gate::authorize('integrations.configure');
        Gate::authorize('settings.integration');
        self::authorizeAdministrator();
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
        Gate::authorize('integrations.configure');
        Gate::authorize('settings.integration');
        self::authorizeAdministrator();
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
        Gate::authorize('integrations.configure');
        Gate::authorize('settings.integration');
        self::authorizeAdministrator();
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
        Gate::authorize('integrations.sync');
        self::authorizeAdministrator();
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
        Gate::authorize('interfaceh.generate');
        self::authorizeAdministrator();
        $token = bin2hex(random_bytes(32));
        $now = now();

        DB::transaction(function () use ($token, $now): void {
            $current = DB::table('interfaceh_api_tokens')->where('id', 1)->lockForUpdate()->first();
            if ($current?->active) {
                Gate::authorize('interfaceh.revoke');
            }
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
        Gate::authorize('interfaceh.revoke');
        self::authorizeAdministrator();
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
        Gate::authorize('backups.create');
        self::authorizeAdministrator();
        Audit::record('backup.requested');
        RunBackup::dispatch();
        $this->notify('Respaldo solicitado. Se mostrará solamente cuando finalice correctamente.');
    }

    public function editUser(int $id): void
    {
        Gate::authorize('users.edit');
        $this->resetForm();
        $user = $this->usersVisibleTo(auth()->user())->findOrFail($id);
        abort_unless(! $user->isHiddenFromInterface(), 403);
        $this->editingId = $id;
        $this->name = $user->name;
        $this->email = $user->email;
        $this->role = $user->roles->first()?->name ?? 'Operador';
    }

    public function saveUser(): void
    {
        Gate::authorize($this->editingId === null ? 'users.create' : 'users.edit');
        $this->validate([
            'name' => 'required|string|max:255',
            'email' => ['required', 'email', 'max:255', Rule::unique('users')->ignore($this->editingId)],
            'password' => ($this->editingId ? 'nullable' : 'required').'|string|min:12|max:128',
            'role' => ['required', Rule::exists('roles', 'name')->where('guard_name', 'web')],
        ]);
        if (in_array(mb_strtolower(trim($this->email)), User::hiddenEmails(), true)) {
            $this->addError('email', 'Ese correo está reservado para la cuenta administrativa del sistema.');

            return;
        }
        DB::transaction(function () {
            $user = $this->editingId ? $this->usersVisibleTo(auth()->user())->lockForUpdate()->findOrFail($this->editingId) : new User;
            abort_unless(! $user->isHiddenFromInterface(), 403);
            $actor = auth()->user();
            $companyIds = app(CompanyAccess::class)->companyIds($actor);
            $role = Role::where('name', $this->role)->where('guard_name', 'web')->firstOrFail();
            if ($companyIds !== null && ($this->role === 'Administrador'
                || DB::table('company_role')->where('role_id', $role->id)->whereNotIn('company_id', $companyIds)->exists())) {
                $this->addError('role', 'No puede asignar un rol con acceso a empresas que no tiene autorizadas.');

                return;
            }
            if ($user->hasRole('Administrador') && ! $actor->hasRole('Administrador')) {
                abort(403);
            }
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

    private function usersVisibleTo(User $viewer): Builder
    {
        $query = User::query()->where('visible', true)->whereNotIn(DB::raw('LOWER(email)'), User::hiddenEmails());
        $companyIds = app(CompanyAccess::class)->companyIds($viewer);
        if ($companyIds === null) {
            return $query;
        }
        if ($companyIds === []) {
            return $query->whereRaw('1 = 0');
        }
        $allowedRoleIds = DB::table('company_role')->whereIn('company_id', $companyIds)->select('role_id');
        $unallowedRoleIds = DB::table('company_role')->whereNotIn('company_id', $companyIds)->select('role_id');

        return $query->whereHas('roles', fn ($roles) => $roles->whereIn('roles.id', $allowedRoleIds))
            ->whereDoesntHave('roles', fn ($roles) => $roles->whereIn('roles.id', $unallowedRoleIds));
    }

    private function rolesVisibleTo(User $viewer): Collection
    {
        $query = Role::with('permissions');
        $companyIds = app(CompanyAccess::class)->companyIds($viewer);
        if ($companyIds === null) {
            return $query->get();
        }
        if ($companyIds === []) {
            return new Collection;
        }
        $allowedRoleIds = DB::table('company_role')->whereIn('company_id', $companyIds)->select('role_id');
        $unallowedRoleIds = DB::table('company_role')->whereNotIn('company_id', $companyIds)->select('role_id');

        return $query->whereIn('id', $allowedRoleIds)->whereNotIn('id', $unallowedRoleIds)->get();
    }

    public function createRole(): void
    {
        Gate::authorize('roles.edit');
        abort_unless(auth()->user()->hasRole('Administrador'), 403);
        $this->closeRoleEditor();
        $this->showRoleEditor = true;
    }

    public function editRole(int $id): void
    {
        Gate::authorize('roles.edit');
        abort_unless(auth()->user()->hasRole('Administrador'), 403);
        $role = Role::with('permissions')->findOrFail($id);
        abort_if($role->name === 'Administrador', 403);

        $this->editingRoleId = $role->id;
        $this->rolePermissions = $role->permissions->pluck('name')->all();
        $this->roleCompanyIds = DB::table('company_role')->where('role_id', $role->id)->pluck('company_id')->map(fn ($id) => (string) $id)->all();
        $this->showRoleEditor = true;
    }

    public function saveRole(): void
    {
        Gate::authorize('roles.edit');
        abort_unless(auth()->user()->hasRole('Administrador'), 403);
        $creating = $this->editingRoleId === null;
        $this->roleName = trim($this->roleName);
        $this->validate([
            'roleName' => $creating ? ['required', 'string', 'max:50', Rule::unique('roles', 'name')->where('guard_name', 'web')] : [],
            'editingRoleId' => ['nullable', 'integer', Rule::exists('roles', 'id')->where('guard_name', 'web')],
            'rolePermissions' => 'array',
            'rolePermissions.*' => ['string', 'distinct', Rule::exists('permissions', 'name')->where('guard_name', 'web')],
            'roleCompanyIds' => 'array',
            'roleCompanyIds.*' => ['integer', 'distinct', 'exists:companies,id'],
        ], attributes: ['roleName' => 'nombre del rol']);
        $role = $creating ? null : Role::with('permissions')->findOrFail($this->editingRoleId);
        abort_if($role?->name === 'Administrador', 403);
        $before = $creating ? null : [
            'permissions' => $role->permissions->pluck('name')->all(),
            'companies' => DB::table('company_role')->where('role_id', $role->id)->pluck('company_id')->map(fn ($id) => (int) $id)->all(),
        ];
        $companyIds = array_map('intval', $this->roleCompanyIds);

        DB::transaction(function () use ($role, $companyIds, $before, $creating): void {
            $role ??= Role::create(['name' => $this->roleName, 'guard_name' => 'web']);
            $role->syncPermissions($this->rolePermissions);
            DB::table('company_role')->where('role_id', $role->id)->delete();
            if ($companyIds !== []) {
                DB::table('company_role')->insert(array_map(fn (int $companyId) => [
                    'role_id' => $role->id,
                    'company_id' => $companyId,
                ], $companyIds));
            }
            Audit::record($creating ? 'created' : 'updated', $role, [
                'before' => $before,
                'after' => ['name' => $role->name, 'permissions' => $this->rolePermissions, 'companies' => $companyIds],
            ]);
        });

        $this->closeRoleEditor();
        $this->notify($creating ? 'Rol creado.' : 'Permisos y empresas del rol guardados.');
    }

    public function closeRoleEditor(): void
    {
        $this->showRoleEditor = false;
        $this->editingRoleId = null;
        $this->roleName = '';
        $this->rolePermissions = [];
        $this->roleCompanyIds = [];
        $this->resetValidation();
    }

    public function applyFilters(): void
    {
        Gate::authorize('movements.view');
        $filters = $this->filters();
        if ($this->section === 'movements-people') {
            $filters['vehicle'] = $filters['card'] = '';
            $this->validate(['person' => 'required|integer']);
        } elseif ($this->section === 'movements-vehicles') {
            $filters['person'] = $filters['card'] = '';
            $this->validate(['vehicle' => 'required|integer']);
        }
        $filters = MovementQuery::filters($filters);
        $access = app(CompanyAccess::class);
        if ($this->section === 'movements-people' && ! $access->constrain(Person::query(), 'people.company_id', auth()->user())->whereKey($filters['person'])->exists()) {
            throw ValidationException::withMessages(['person' => 'No tiene acceso a la persona seleccionada.']);
        }
        if ($this->section === 'movements-vehicles' && ! $access->constrainVehicles(Vehicle::query(), auth()->user())->whereKey($filters['vehicle'])->exists()) {
            throw ValidationException::withMessages(['vehicle' => 'No tiene acceso al vehículo seleccionado.']);
        }
        $this->appliedFilters = $filters;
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
        $user = auth()->user();
        $access = app(CompanyAccess::class);
        $companyIds = $access->companyIds($user);
        $rows = match ($this->section) {
            'people', 'inactive-people' => $access->constrain(Person::with(['group', 'company']), 'people.company_id', $user)
                ->where('active', $this->section === 'people')
                ->when(($vehicleGroups = app(ApplyGroupStatus::class)->vehicleGroupIds()) !== [], fn ($q) => $q->where(fn ($q) => $q->whereNull('group_id')->orWhereNotIn('group_id', $vehicleGroups)))
                ->where(fn ($q) => $q->where('name', 'like', '%'.$this->search.'%')->orWhere('employee_number', 'like', '%'.$this->search.'%'))->orderBy('name')->paginate(20),
            'vehicles', 'personal-vehicles', 'company-vehicles', 'inactive-vehicles' => $access->constrainVehicles(Vehicle::query(), $user)
                ->with([
                    'assignments' => fn ($q) => $q->whereNull('revoked_at')->with('tag')
                        ->when($this->section === 'personal-vehicles', fn ($query) => $query->with([
                            'person' => fn ($people) => $access->constrain($people->getQuery(), 'people.company_id', $user),
                        ]))->orderBy('id'),
                    'hikcentralRfidTag' => fn ($q) => $q->whereNull('removed_at'),
                ])
                ->where('active', $this->section !== 'inactive-vehicles')
                ->when($this->section === 'personal-vehicles', fn ($q) => $q->where('ownership', 'personal'))
                ->when($this->section === 'company-vehicles', fn ($q) => $q->where('ownership', 'company'))
                ->where('plate', 'like', '%'.$this->search.'%')->orderBy('plate')->paginate(20),
            'companies' => $access->constrain(Company::with('hikcentralGroups'), 'companies.id', $user)
                ->when($this->search !== '', fn ($query) => $query->whereAny(['name', 'short_name', 'location'], 'like', '%'.$this->search.'%'))
                ->orderBy('name')->orderBy('id')->paginate(20),
            'devices' => $access->constrain(Device::with('company')->withCount('readers'), 'devices.company_id', $user)->orderBy('name')->paginate(20),
            'groups', 'inactive-groups' => $access->constrainGroups(Group::with('parent')->withCount('people'), $user)
                ->when($this->section === 'groups', fn ($q) => $q->whereNull('removed_at'), fn ($q) => $q->whereNotNull('removed_at'))
                ->where('name', 'like', '%'.$this->search.'%')->orderBy('name')->orderBy('id')->paginate(20),
            'rfid' => $access->constrainAssignments(RfidAssignment::with(['person', 'vehicle', 'tag']), $user)->latest('id')->paginate(20),
            'rfid-tags', 'rfid-tags-people', 'rfid-tags-vehicles', 'rfid-tags-unassigned' => $access->constrainRfidTags(RfidTag::query(), $user)->whereNull('removed_at')
                ->with([
                    'activeAssignment.vehicle' => fn ($q) => $access->constrainVehicles($q->getQuery(), $user),
                    'activeAssignment.person' => fn ($q) => $access->constrain($q->getQuery(), 'people.company_id', $user),
                    'hikcentralVehicle' => fn ($q) => $access->constrainVehicles($q->getQuery(), $user),
                ])
                ->when($this->section === 'rfid-tags-vehicles', fn ($query) => $query->with([
                    'activeAssignment.vehicle.assignments' => fn ($assignments) => $assignments->whereNull('revoked_at')
                        ->with(['person' => fn ($people) => $access->constrain($people->getQuery(), 'people.company_id', $user)])
                        ->orderBy('id'),
                ]))
                ->when($this->section === 'rfid-tags-people', fn ($query) => $query->whereHas('activeAssignment', fn ($assignment) => $assignment
                    ->whereNull('revoked_at')->whereNull('vehicle_id')
                    ->whereHas('person', fn ($people) => $access->constrain($people, 'people.company_id', $user))))
                ->when($this->section === 'rfid-tags-vehicles', fn ($query) => $query->whereHas('activeAssignment', fn ($assignment) => $assignment
                    ->whereNull('revoked_at')->whereHas('vehicle', fn ($vehicles) => $access->constrainVehicles($vehicles, $user))))
                ->when($this->section === 'rfid-tags-unassigned', fn ($query) => $query
                    ->whereDoesntHave('activeAssignment', fn ($assignment) => $assignment->whereNull('revoked_at')))
                ->where('number', 'like', '%'.$this->search.'%')->latest('id')->paginate(20),
            'inactive-rfid' => $access->constrainRfidTags(RfidTag::query(), $user)->whereNotNull('removed_at')->with(['assignments' => fn ($q) => $q->with(['person', 'vehicle'])->latest('id')])
                ->where('number', 'like', '%'.$this->search.'%')->latest('removed_at')->latest('id')->paginate(20),
            'users' => $this->usersVisibleTo($user)->with('roles')->orderBy('name')->paginate(20),
            'movements' => MovementQuery::build($this->appliedFilters, $user)->paginate(25),
            'movements-people', 'movements-vehicles' => filled($this->appliedFilters[$this->section === 'movements-people' ? 'person' : 'vehicle'] ?? null)
                ? MovementQuery::build($this->appliedFilters, $user)->paginate(25) : null,
            default => $isAudit ? AuditLog::query($this->section, $user)->paginate(30) : null,
        };

        return view('livewire.workspace', [
            'rows' => $rows,
            'isAudit' => $isAudit,
            'hikcentralGroups' => $this->section === 'integrations'
                ? Group::whereNotNull('hikcentral_index_code')->whereNull('removed_at')->orderBy('name')->get(['id', 'name', 'hikcentral_index_code'])
                : collect(),
            'hikcentralDevices' => $this->section === 'devices' && Gate::allows('devices.create') && $user->hasRole('Administrador')
                ? HikCentralDevice::whereNull('device_id')->whereNull('removed_at')->orderBy('name')->get()
                : collect(),
            'deviceReaders' => $this->section === 'devices' && Gate::allows('devices.view')
                ? DeviceReader::with('device')->whereHas('device', fn ($query) => $access->constrain($query, 'devices.company_id', $user))
                    ->join('devices', 'devices.id', '=', 'device_readers.device_id')
                    ->orderBy('devices.name')->orderBy('device_readers.door_name')->orderBy('device_readers.external_id')->select('device_readers.*')->get()
                : collect(),
            'summary' => $this->section === 'summary' ? $this->summary() : null,
            'areaDashboard' => $this->section === 'areas-dashboard' ? $this->areaDashboard() : null,
            'companies' => in_array($this->section, ['devices', 'people', 'vehicles', 'personal-vehicles', 'company-vehicles', 'inactive-vehicles', 'rfid-tags', 'rfid-tags-unassigned', 'users']) ? $access->constrain(Company::query(), 'companies.id', $user)->orderBy('name')->get(['id', 'name', 'short_name']) : collect(),
            'companyHikcentralGroups' => $this->section === 'companies' && $this->showCompanyModal && $user->hasRole('Administrador')
                ? Group::whereNotNull('hikcentral_index_code')
                    ->whereNotIn('hikcentral_index_code', array_filter([
                        Settings::get(ApplyGroupStatus::HIKCENTRAL_SETTING),
                        Settings::get(ApplyGroupStatus::HIKCENTRAL_VEHICLE_SETTING),
                    ], fn ($code) => $code !== null && $code !== ''))
                    ->where(fn ($query) => $query->whereNull('removed_at')
                        ->orWhereIn('id', $this->companyHikcentralGroupIds))->orderBy('name')->orderBy('id')->get()
                : collect(),
            'hikcentralSyncStatus' => $this->section === 'integrations' ? HikCentralSync::all()->keyBy('resource') : collect(),
            'hikcentralSyncHistory' => $this->section === 'logs-hikcentral' ? $this->hikcentralSyncHistory() : collect(),
            'inactiveSummary' => $this->section === 'inactive-summary' ? $this->inactiveSummary() : [],
            'rfidTags' => $this->section === 'rfid' && $this->showAssignmentModal
                ? $access->constrainRfidTags(RfidTag::query(), $user)->available()->orderBy('number')->get() : collect(),
            'vehicleRfidTags' => in_array($this->section, ['vehicles', 'personal-vehicles', 'company-vehicles']) && $this->showVehicleModal && $this->editingId === null
                ? $access->constrainRfidTags(RfidTag::query(), $user)->available()
                    ->when($this->vehicleOwnership === 'company' && $this->vehicleCompanyId !== '',
                        fn ($query) => $query->where(fn ($tags) => $tags->whereNull('company_id')->orWhere('company_id', $this->vehicleCompanyId)))
                    ->orderBy('number')->get(['id', 'number', 'hikcentral_name'])
                : collect(),
            'vehicleResponsibles' => in_array($this->section, ['vehicles', 'personal-vehicles', 'company-vehicles', 'inactive-vehicles'])
                && $this->showVehicleModal && $this->editingId !== null && $this->vehicleOwnership === 'personal'
                ? $access->constrain(Person::query(), 'people.company_id', $user)->where('active', true)->orderBy('name')->get(['id', 'name', 'employee_number'])
                : collect(),
            'interfaceHTokenActive' => $this->section === 'interfaceh'
                && DB::table('interfaceh_api_tokens')->where('id', 1)->where('active', true)->exists(),
            'assignmentPeople' => $this->section === 'rfid' && $this->showAssignmentModal
                ? $access->constrain(Person::query(), 'people.company_id', $user)->where('active', true)
                    ->where('name', 'like', '%'.$this->personSearch.'%')->orderBy('name')->get() : collect(),
            'people' => in_array($this->section, ['movements', 'movements-people']) ? $access->constrain(Person::query(), 'people.company_id', $user)->orderBy('name')->get() : collect(),
            'vehicles' => in_array($this->section, ['rfid', 'movements', 'movements-vehicles'])
                ? $access->constrainVehicles(Vehicle::query(), $user)
                    ->when($this->section === 'rfid', fn ($q) => $q->where('active', true)
                        ->whereDoesntHave('assignments', fn ($q) => $q->whereNull('revoked_at'))
                        ->whereDoesntHave('hikcentralRfidTag', fn ($q) => $q->whereNull('removed_at')))
                    ->orderBy('plate')->get() : collect(),
            'devices' => in_array($this->section, ['rfid', 'movements', 'movements-people', 'movements-vehicles']) ? $access->constrain(Device::query(), 'devices.company_id', $user)->orderBy('name')->get() : collect(),
            'provisionings' => $this->section === 'rfid' ? Provisioning::with(['device', 'assignment.tag'])
                ->whereHas('assignment', fn ($query) => $access->constrainAssignments($query, $user))
                ->whereHas('device', fn ($query) => $access->constrain($query, 'devices.company_id', $user))
                ->latest('id')->limit(100)->get() : collect(),
            'roles' => $this->section === 'users' ? $this->rolesVisibleTo($user) : collect(),
            'permissions' => $this->section === 'users' ? Permission::where('guard_name', 'web')->orderBy('name')->get() : collect(),
            'roleCompanies' => $this->section === 'users' && $user->hasRole('Administrador') ? Company::orderBy('name')->get(['id', 'name']) : collect(),
            'roleCompanyNames' => $this->section === 'users'
                ? DB::table('company_role')->join('companies', 'companies.id', '=', 'company_role.company_id')
                    ->select('company_role.role_id', 'companies.name')->orderBy('companies.name')->get()->groupBy('role_id')
                : collect(),
            'timezones' => $this->section === 'timezone' ? timezone_identifiers_list() : [],
            'backups' => $this->section === 'backups' ? app(BackupArchives::class)->files() : collect(),
            'backupActivity' => $this->section === 'backups'
                ? Activity::query()->whereIn('description', [
                    'backup.requested', 'backup.completed', 'backup.failed', 'backup.downloaded',
                    'backup.uploaded', 'backup.restore.requested', 'backup.restore.completed', 'backup.restore.failed',
                ])->latest('id')->limit(10)->get()
                : collect(),
        ]);
    }

    /**
     * Quick view for the configured day: passages by device company.
     */
    private function summary(): array
    {
        $start = CarbonImmutable::now(Settings::timezone())->startOfDay();
        $user = auth()->user();
        $access = app(CompanyAccess::class);
        $companyIds = $access->companyIds($user);
        $events = app(RecentAccessPassages::class)->countsForDay($start->utc(), $start->addDay()->utc());
        $areas = $access->constrain(Area::query(), 'areas.company_id', $user)->get();
        $areaCounts = app(AreaOccupancy::class)->counts($areas, includeVehicles: false);
        $configuredAreaIds = AreaReaderAssignment::whereIn('area_id', $areas->modelKeys())
            ->whereNull('ended_at')->distinct()->pluck('area_id');
        $configuredCompanies = $areas->whereIn('id', $configuredAreaIds)->pluck('company_id')->map(fn ($id) => (int) $id)->unique()->all();
        $peopleInside = $areas->whereNull('parent_id')->groupBy('company_id')
            ->map(fn ($roots) => $roots->sum(fn (Area $area) => $areaCounts[$area->id]['people']));
        $empty = ['people' => ['entry' => 0, 'exit' => 0], 'vehicles' => ['entry' => 0, 'exit' => 0]];
        $totals = $empty;
        foreach ($events as $counts) {
            foreach (['people', 'vehicles'] as $type) {
                foreach (['entry', 'exit'] as $direction) {
                    $totals[$type][$direction] += $counts[$type][$direction];
                }
            }
        }
        $companies = $access->constrain(Company::withCount(['devices' => fn ($query) => $access->constrain($query, 'devices.company_id', $user)]), 'companies.id', $user)
            ->orderBy('name')->get()
            ->map(fn (Company $company) => [
                'name' => $company->name, 'short_name' => $company->short_name, 'devices' => $company->devices_count,
                'events' => $events[$company->id] ?? $empty,
                'people_inside' => in_array((int) $company->id, $configuredCompanies, true) ? ($peopleInside[$company->id] ?? 0) : null,
            ])
            ->all();
        if ($companyIds === null && (($unassigned = Device::whereNull('company_id')->count()) > 0 || isset($events[0]))) {
            $companies[] = ['name' => 'Sin empresa', 'short_name' => '—', 'devices' => $unassigned, 'events' => $events[0] ?? $empty, 'people_inside' => null];
        }

        return [
            'date' => $start->format('Y-m-d'),
            'events_today' => $totals,
            'companies' => $companies,
        ];
    }

    /**
     * Estimated occupancy by company and root area, with subareas in tree order.
     */
    private function areaDashboard(): array
    {
        // Livewire polls call render() without mount(), so the permission is checked again.
        self::authorizeSection('areas-dashboard');
        $areas = app(CompanyAccess::class)->constrain(Area::with('company'), 'areas.company_id', auth()->user())
            ->orderBy('name')->orderBy('id')->get();
        $counts = app(AreaOccupancy::class)->counts($areas);
        $children = $areas->groupBy(fn (Area $area) => (int) $area->parent_id);
        $configured = [];
        foreach (AreaReaderAssignment::whereIn('area_id', $areas->modelKeys())->whereNull('ended_at')->distinct()->pluck('area_id') as $id) {
            for ($area = $areas->find($id); $area !== null; $area = $areas->find($area->parent_id)) {
                $configured[$area->id] = true;
            }
        }
        $row = fn (Area $area, int $depth) => [
            'id' => $area->id, 'name' => $area->name, 'depth' => $depth,
            'configured' => isset($configured[$area->id]), ...$counts[$area->id],
        ];
        $descendants = function (Area $parent, int $depth) use (&$descendants, $children, $row): array {
            $rows = [];
            foreach ($children->get($parent->id, []) as $area) {
                array_push($rows, $row($area, $depth), ...$descendants($area, $depth + 1));
            }

            return $rows;
        };
        $companies = $children->get(0, collect())->groupBy('company_id')
            ->map(function ($roots) use ($row, $descendants): array {
                $cards = $roots->map(fn (Area $area) => [...$row($area, 0), 'subareas' => $descendants($area, 1)])->values();

                return [
                    'id' => $roots->first()->company_id, 'name' => $roots->first()->company->name,
                    'people' => $cards->sum('people'), 'vehicles' => $cards->sum('vehicles'), 'areas' => $cards->all(),
                ];
            })->sortBy('name')->values();

        return [
            'people' => $companies->sum('people'),
            'vehicles' => $companies->sum('vehicles'),
            'companies' => $companies->all(),
        ];
    }

    private static function authorizeSection(string $section): void
    {
        abort_unless(self::canAccessSection(auth()->user(), $section), 403);
    }

    private static function authorizeAdministrator(): void
    {
        abort_unless(auth()->user()?->hasRole('Administrador'), 403);
    }

    private static function canAccessSection(?User $user, string $section): bool
    {
        return $user !== null
            && (! in_array($section, self::ADMIN_ONLY_SECTIONS, true) || $user->hasRole('Administrador'))
            && $user->canAny((array) self::SECTIONS[$section][1]);
    }

    private function inactiveSummary(): array
    {
        $summary = [];
        $user = auth()->user();
        $access = app(CompanyAccess::class);
        if (Gate::allows('people.view')) {
            $people = $access->constrain(Person::query(), 'people.company_id', $user);
            $summary['people'] = ['total' => (clone $people)->where('active', false)->count(), 'of' => (clone $people)->count()];
        }
        if (Gate::allows('vehicles.view')) {
            $vehicles = $access->constrainVehicles(Vehicle::query(), $user);
            $summary['vehicles'] = ['total' => (clone $vehicles)->where('active', false)->count(), 'of' => (clone $vehicles)->count()];
        }
        if (Gate::allows('rfid.view')) {
            // A tag is inactive when no current assignment holds it.
            $tags = $access->constrainRfidTags(RfidTag::query(), $user);
            $inactive = (clone $tags)->whereDoesntHave('activeAssignment');
            $summary['rfid'] = [
                'total' => (clone $inactive)->count(),
                'of' => (clone $tags)->count(),
                'removed' => (clone $tags)->whereNotNull('removed_at')->count(),
                'revoked' => (clone $inactive)->whereNull('removed_at')->has('assignments')->count(),
                'unassigned' => (clone $inactive)->whereNull('removed_at')->doesntHave('assignments')->count(),
            ];
        }
        if (Gate::allows('groups.view')) {
            $groups = $access->constrainGroups(Group::query(), $user);
            $summary['groups'] = ['total' => (clone $groups)->whereNotNull('removed_at')->count(), 'of' => (clone $groups)->count()];
        }

        return $summary;
    }

    public static function menuGroupsFor(User $user): array
    {
        return array_filter(array_map(
            fn (array $sections) => array_filter(
                $sections,
                fn (string $section) => self::canAccessSection($user, $section),
            ),
            self::MENU_GROUPS,
        ));
    }

    public static function homeSectionFor(User $user): ?string
    {
        if (self::canAccessSection($user, 'vehicle-events')) {
            return 'vehicle-events';
        }
        foreach (self::MENU_GROUPS as $sections) {
            foreach ($sections as $section) {
                if (self::canAccessSection($user, $section)) {
                    return $section;
                }
            }
        }

        return null;
    }
}
