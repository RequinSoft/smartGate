<?php

namespace Tests\Feature;

use App\Jobs\SyncHikCentral;
use App\Livewire\Workspace;
use App\Models\Company;
use App\Models\Device;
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
use App\Services\ImportPeople;
use App\Services\RfidService;
use App\Services\SyncHikCentralDirectory;
use App\Support\Audit;
use App\Support\HikCentralEventTypes;
use App\Support\Settings;
use Database\Seeders\RoleSeeder;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use RuntimeException;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class HikCentralSyncTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = 'https://hikcentral.example/artemis/api/resource/v1';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        config([
            'hikvision.hikcentral.url' => 'https://hikcentral.example',
            'hikvision.hikcentral.key' => 'key',
            'hikvision.hikcentral.secret' => 'secret',
        ]);
        Http::preventStrayRequests();
    }

    public function test_admin_can_save_independent_enabled_flags_and_intervals_and_queue_manual_sync(): void
    {
        Queue::fake();
        $admin = User::factory()->create()->assignRole('Administrador');
        $view = Livewire::actingAs($admin)->test(Workspace::class, ['section' => 'integrations'])
            ->assertSee('Habilitar personas')->assertSee('Habilitar grupos')->assertSee('Habilitar tarjetas')->assertSee('Habilitar fotos')
            ->set('hikcentralSync.people.enabled', false)
            ->set('hikcentralSync.groups.enabled', true)
            ->set('hikcentralSync.groups.minutes', -1)
            ->set('hikcentralSync.cards.enabled', true)
            ->set('hikcentralSync.cards.minutes', 15)
            ->set('hikcentralSync.photos.enabled', true)
            ->set('hikcentralSync.photos.minutes', 0)
            ->call('saveHikcentralSync')->assertHasErrors('hikcentralSync.groups.minutes')
            ->set('hikcentralSync.groups.minutes', 1440)
            ->call('saveHikcentralSync')->assertHasNoErrors();

        $this->assertDatabaseHas('hikcentral_syncs', ['resource' => 'people', 'enabled' => false]);
        $this->assertDatabaseHas('hikcentral_syncs', ['resource' => 'groups', 'enabled' => true, 'interval_minutes' => 1440]);
        $this->assertDatabaseHas('hikcentral_syncs', ['resource' => 'cards', 'enabled' => true, 'interval_minutes' => 15, 'configured_by' => $admin->id]);
        $this->assertDatabaseHas('hikcentral_syncs', ['resource' => 'photos', 'enabled' => true, 'interval_minutes' => 0]);
        $view->call('syncHikcentralNow')->assertHasNoErrors();
        Queue::assertPushed(SyncHikCentral::class, fn (SyncHikCentral $job) => $job->manual);
    }

    public function test_sync_preferences_require_settings_permission_and_event_types_for_events(): void
    {
        $importer = User::factory()->create()->givePermissionTo(['integrations.configure', 'movements.view']);
        $this->actingAs($importer)->get('/integrations')->assertForbidden();
        Livewire::actingAs($importer)->test(Workspace::class, ['section' => 'vehicle-events'])
            ->call('saveHikcentralSync')->assertForbidden();

        $admin = User::factory()->create()->assignRole('Administrador');
        Livewire::actingAs($admin)->test(Workspace::class, ['section' => 'integrations'])
            ->set('hikcentralSync.events.enabled', true)
            ->set('hikcentralEventTypes', [])
            ->call('saveHikcentralSync')->assertHasErrors('hikcentralEventTypes')
            ->set('hikcentralEventTypes', ['999'])
            ->call('saveHikcentralSync')->assertHasErrors('hikcentralEventTypes.0')
            ->set('hikcentralEventTypes', ['198914'])
            ->set('hikcentralSync.cards.enabled', true)
            ->call('saveHikcentralSync')->assertHasNoErrors();
        $this->assertDatabaseHas('hikcentral_syncs', ['resource' => 'cards', 'enabled' => true]);
        $this->assertSame([198914], HikCentralEventTypes::selected());
    }

    public function test_hikcentral_history_shows_the_twenty_latest_results_to_administrators(): void
    {
        $admin = User::factory()->create()->assignRole('Administrador');
        $view = Livewire::actingAs($admin)->test(Workspace::class, ['section' => 'logs-hikcentral'])
            ->assertSee('Aún no hay resultados de sincronización registrados.');
        $this->assertSame(['logs-hikcentral'], Workspace::menuGroupsFor($admin)['Logs']);

        Audit::record('hikcentral.sync.completed', properties: ['resource' => 'people', 'manual' => true, 'count' => 12345]);
        for ($i = 0; $i < 18; $i++) {
            Audit::record('hikcentral.sync.completed', properties: ['resource' => 'photos', 'manual' => false, 'photos' => 0]);
        }
        Audit::record('hikcentral.sync.completed', properties: ['resource' => 'cards', 'manual' => false, 'assigned' => 3, 'skipped' => 0]);
        Audit::record('hikcentral.sync.failed', properties: ['resource' => 'groups', 'manual' => true, 'error_type' => 'ConnectionException']);
        Audit::record('hikcentral.sync.requested');

        $view->call('$refresh')->assertSee('Tarjetas asignadas: 3');
        $this->actingAs($admin)->get('/integrations')->assertOk()->assertSee('Logs de sync de HikCentral')->assertDontSee('hikcentral-sync-result-');
        $this->actingAs($admin)->get('/logs-hikcentral')->assertOk()->assertSeeInOrder([
            'Últimos intentos de sincronización', 'Grupos', 'Manual', 'Fallido', 'No se pudo conectar con HikCentral.',
            'Tarjetas', 'Automática', 'Completado', 'Tarjetas asignadas: 3', 'Omitidas: 0', 'Fotos guardadas: 0',
        ])->assertDontSee('Personas procesadas: 12345');
        $this->assertSame(20, substr_count($view->html(), 'wire:key="hikcentral-sync-result-'));

        $importer = User::factory()->create()->givePermissionTo('integrations.view');
        $this->actingAs($importer)->get('/logs-hikcentral')->assertForbidden();
    }

    public function test_automatic_jobs_use_each_saved_interval_and_skip_manual_or_disabled_resources(): void
    {
        Queue::fake();
        $this->freezeTime();
        Http::fake([
            self::BASE.'/org/orgList' => $this->listing([]),
            self::BASE.'/person/personList' => $this->listing([]),
        ]);
        HikCentralSync::findOrFail('people')->update(['interval_minutes' => 0]);
        HikCentralSync::findOrFail('groups')->update(['enabled' => true, 'interval_minutes' => 60, 'last_started_at' => now()]);
        HikCentralSync::findOrFail('cards')->update(['enabled' => false, 'interval_minutes' => 1]);
        HikCentralSync::findOrFail('photos')->update(['enabled' => true, 'interval_minutes' => 10, 'last_started_at' => now()]);

        $this->travel(9)->minutes();
        SyncHikCentral::dispatchDue();
        Queue::assertNothingPushed();

        $this->travel(1)->minute();
        SyncHikCentral::dispatchDue();
        Queue::assertPushed(SyncHikCentral::class, fn (SyncHikCentral $job) => ! $job->manual);
        $this->runJob();
        Http::assertSentCount(1);
        Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/orgList'));
        $this->assertDatabaseMissing('hikcentral_syncs', ['resource' => 'photos', 'last_started_at' => null]);
        $this->assertDatabaseHas('hikcentral_syncs', ['resource' => 'people', 'last_started_at' => null]);
        $this->assertDatabaseHas('hikcentral_syncs', ['resource' => 'cards', 'last_started_at' => null]);

        $this->travel(50)->minutes();
        $this->runJob();
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/orgList'));
    }

    public function test_manual_sync_links_groups_and_photos_and_assigns_only_new_cards_locally(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create()->assignRole('Administrador');
        $owner = Person::create(['employee_number' => '002', 'name' => 'Titular local']);
        app(RfidService::class)->assign('0002', $owner->id, null, [], $admin);
        $person = Person::create(['employee_number' => '001', 'name' => 'Importado']);
        $revoked = app(RfidService::class)->assign('0003', $person->id, null, [], $admin);
        app(RfidService::class)->revoke($revoked->id);
        HikCentralSync::query()->whereKeyNot('devices')->update(['enabled' => true]);
        HikCentralSync::findOrFail('cards')->update(['configured_by' => $admin->id]);
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAACklEQVR4nGNgAAAAAgABSK+kcQAAAABJRU5ErkJggg==', true);
        Http::fake([
            self::BASE.'/org/orgList' => $this->listing([
                ['orgIndexCode' => 'org-b', 'orgName' => 'Norte', 'parentOrgIndexCode' => 'org-a'],
                ['orgIndexCode' => 'org-a', 'orgName' => 'Empresa', 'parentOrgIndexCode' => '0'],
            ]),
            self::BASE.'/person/personList' => $this->listing([
                ['personId' => 'id-001', 'personCode' => '001', 'personName' => 'Nombre HikCentral',
                    'orgIndexCode' => 'org-b', 'personPhoto' => ['picUri' => 'https://remote.example/photo']],
            ]),
            self::BASE.'/person/personCode/personInfo' => Http::response(['code' => '0', 'data' => [
                'personCode' => '001', 'personId' => 'id-001', 'cards' => [
                    ['cardNo' => '0001'], ['cardNo' => '0002'], ['cardNo' => '0003'], ['cardNo' => 'A01'],
                ],
            ]]),
            self::BASE.'/person/picture_data' => fn () => Http::response('data:image/png;base64,'.base64_encode($png), 200, ['Content-Type' => 'image/png']),
        ]);

        $this->runJob(manual: true);
        $this->runJob(manual: true);
        $person->refresh();
        $this->assertSame('Nombre HikCentral', $person->name);
        $this->assertSame('org-b', $person->group->hikcentral_index_code);
        $this->assertSame('org-a', $person->group->parent->hikcentral_index_code);
        $this->assertSame($png, Storage::disk('local')->get($person->hikcentral_photo_path));
        $this->assertDatabaseCount('groups', 2);
        $this->assertDatabaseCount('provisionings', 0);
        $this->assertDatabaseCount('rfid_assignments', 3);
        $this->assertSame(['0001'], RfidAssignment::where('person_id', $person->id)->whereNull('revoked_at')->get()->map(fn (RfidAssignment $assignment) => $assignment->tag->number)->all());
        $this->assertDatabaseHas('rfid_assignments', ['person_id' => $owner->id, 'revoked_at' => null]);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/personInfo')
            && ! $request->hasHeader('userId') && $request['personCode'] === '001' && $request['appendInfo'] === [6, 19]);
        Http::assertSent(fn (Request $request) => $request->url() === self::BASE.'/person/picture_data'
            && $request['personId'] === 'id-001' && $request['picUri'] === 'https://remote.example/photo');
        $this->actingAs($admin)->get('/people')->assertOk()->assertSee('<img class="person-photo" src="'.route('people.photo', $person).'"', false);
        $this->actingAs($admin)->get(route('people.photo', $person))->assertOk()->assertHeader('content-type', 'image/png');
        $this->actingAs(User::factory()->create()->assignRole('Auditor'))->get(route('people.photo', $person))->assertForbidden();
    }

    public function test_a_failed_resource_is_audited_without_stopping_other_enabled_resources(): void
    {
        HikCentralSync::findOrFail('groups')->update(['enabled' => true]);
        HikCentralSync::findOrFail('photos')->update(['enabled' => true]);
        Http::fake([
            self::BASE.'/person/personList' => $this->listing([]),
            self::BASE.'/org/orgList' => $this->listing([
                ['orgIndexCode' => 'org-a', 'orgName' => 'A', 'parentOrgIndexCode' => 'org-b'],
                ['orgIndexCode' => 'org-b', 'orgName' => 'B', 'parentOrgIndexCode' => 'org-a'],
            ]),
        ]);

        try {
            $this->runJob(manual: true);
            $this->fail('La jerarquía cíclica debió marcar el trabajo como incompleto.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Grupos', $exception->getMessage());
        }
        $this->assertSame(0, Group::count());
        $this->assertDatabaseHas('activity_log', ['description' => 'hikcentral.sync.failed', 'properties->resource' => 'groups']);
        $this->assertDatabaseHas('activity_log', ['description' => 'hikcentral.sync.completed', 'properties->resource' => 'photos']);
    }

    public function test_certificate_failure_is_visible_in_sync_history_without_raw_connection_details(): void
    {
        Http::fake([
            self::BASE.'/person/personList' => fn () => Http::failedConnection('cURL error 60: self-signed certificate (internal connection details)'),
        ]);

        try {
            $this->runJob(manual: true);
            $this->fail('La verificación TLS debió impedir la sincronización.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Personas', $exception->getMessage());
        }

        $this->assertDatabaseHas('activity_log', [
            'description' => 'hikcentral.sync.failed',
            'properties->error_type' => 'TlsCertificate',
        ]);
        $admin = User::factory()->create()->assignRole('Administrador');
        $this->actingAs($admin)->get('/logs-hikcentral')->assertOk()
            ->assertSee('No se pudo validar el certificado de HikCentral.')
            ->assertDontSee('internal connection details');
    }

    public function test_inactive_group_deactivates_its_members_and_revokes_their_cards(): void
    {
        $admin = User::factory()->create()->assignRole('Administrador');
        $company = Group::create(['name' => 'Empresa', 'source' => 'hikcentral', 'hikcentral_index_code' => 'org-a']);
        $bajas = Group::create(['name' => 'Inactivos', 'source' => 'hikcentral', 'hikcentral_index_code' => 'org-bajas']);
        $sub = Group::create(['name' => 'Inactivos 2025', 'source' => 'hikcentral', 'hikcentral_index_code' => 'org-sub', 'parent_id' => $bajas->id]);
        $inactive = Person::create(['employee_number' => '001', 'name' => 'En subgrupo', 'group_id' => $sub->id]);
        $card = app(RfidService::class)->assign('0001', $inactive->id, null, [], $admin);
        $active = Person::create(['employee_number' => '002', 'name' => 'Activo', 'group_id' => $company->id]);
        app(RfidService::class)->assign('0002', $active->id, null, [], $admin);
        $moved = Person::create(['employee_number' => '003', 'name' => 'Movido', 'group_id' => $company->id, 'hikcentral_id' => 'id-003']);
        $movedCard = app(RfidService::class)->assign('0003', $moved->id, null, [], $admin);

        Livewire::actingAs($admin)->test(Workspace::class, ['section' => 'integrations'])
            ->assertSee('Grupo de bajas')->assertSee('Inactivos 2025')
            ->set('hikcentralInactiveGroup', 'no-existe')->call('saveHikcentralInactiveGroup')->assertHasErrors('hikcentralInactiveGroup')
            ->set('hikcentralInactiveGroup', 'org-bajas')->call('saveHikcentralInactiveGroup')->assertHasNoErrors();

        $this->assertFalse($inactive->fresh()->active);
        $this->assertNotNull($card->fresh()->revoked_at);
        $this->assertTrue($active->fresh()->active);
        $this->assertDatabaseHas('rfid_assignments', ['person_id' => $active->id, 'revoked_at' => null]);

        HikCentralSync::findOrFail('people')->update(['enabled' => false]);
        HikCentralSync::findOrFail('groups')->update(['enabled' => true]);
        Http::fake([
            self::BASE.'/org/orgList' => $this->listing([
                ['orgIndexCode' => 'org-a', 'orgName' => 'Empresa', 'parentOrgIndexCode' => '0'],
                ['orgIndexCode' => 'org-bajas', 'orgName' => 'Inactivos', 'parentOrgIndexCode' => '0'],
                ['orgIndexCode' => 'org-sub', 'orgName' => 'Inactivos 2025', 'parentOrgIndexCode' => 'org-bajas'],
            ]),
            self::BASE.'/person/personList' => $this->listing([
                ['personId' => 'id-003', 'personCode' => '003', 'personName' => 'Movido', 'orgIndexCode' => 'org-bajas'],
            ]),
        ]);
        $this->runJob(manual: true);

        $this->assertFalse($moved->fresh()->active);
        $this->assertNotNull($movedCard->fresh()->revoked_at);
        $this->actingAs($admin)->get('/logs-hikcentral')->assertOk()->assertSee('Bajas aplicadas: 1');
    }

    public function test_groups_and_cards_deleted_from_hikcentral_become_inactive_and_return_when_they_reappear(): void
    {
        $admin = User::factory()->create()->assignRole('Administrador');
        $person = Person::create(['employee_number' => '001', 'name' => 'Importado']);
        $manual = Person::create(['employee_number' => '900', 'name' => 'Sin HikCentral']);
        app(RfidService::class)->assign('0900', $manual->id, null, [], $admin);
        HikCentralSync::query()->whereIn('resource', ['groups', 'people', 'cards'])->update(['enabled' => true]);
        HikCentralSync::findOrFail('cards')->update(['configured_by' => $admin->id]);
        $groups = fn (bool $withNorte) => $this->listing(array_values(array_filter([
            ['orgIndexCode' => 'org-a', 'orgName' => 'Empresa', 'parentOrgIndexCode' => '0'],
            $withNorte ? ['orgIndexCode' => 'org-b', 'orgName' => 'Norte', 'parentOrgIndexCode' => 'org-a'] : null,
        ])));
        $cards = fn (array $numbers) => Http::response(['code' => '0', 'data' => [
            'personCode' => '001', 'personId' => 'id-001', 'cards' => array_map(fn ($number) => ['cardNo' => $number], $numbers),
        ]]);
        Http::fake([
            self::BASE.'/org/orgList' => Http::sequence()->pushResponse($groups(true))->pushResponse($groups(false))->pushResponse($groups(true)),
            self::BASE.'/person/personList' => $this->listing([
                ['personId' => 'id-001', 'personCode' => '001', 'personName' => 'Importado', 'orgIndexCode' => 'org-a'],
            ]),
            self::BASE.'/person/personCode/personInfo' => Http::sequence()
                ->pushResponse($cards(['0001', '0002']))->pushResponse($cards(['0001']))->pushResponse($cards(['0001', '0002'])),
        ]);

        $this->runJob(manual: true);
        $this->assertDatabaseHas('rfid_assignments', ['person_id' => $person->id, 'revoked_at' => null, 'active_tag_id' => RfidTag::where('number', '0002')->value('id')]);

        $this->runJob(manual: true);
        $removedTag = RfidTag::where('number', '0002')->firstOrFail();
        $this->assertNotNull($removedTag->removed_at);
        $this->assertNull(RfidTag::where('number', '0001')->value('removed_at'));
        $this->assertNull(RfidTag::where('number', '0900')->value('removed_at'));
        $this->assertDatabaseMissing('rfid_assignments', ['rfid_tag_id' => $removedTag->id, 'revoked_at' => null]);
        $this->assertNotNull(Group::where('hikcentral_index_code', 'org-b')->value('removed_at'));
        $this->assertNull(Group::where('hikcentral_index_code', 'org-a')->value('removed_at'));
        $this->actingAs($admin)->get('/inactive-rfid')->assertOk()->assertSee('0002')->assertSee('Importado')->assertDontSee('0900');
        $this->actingAs($admin)->get('/rfid-tags')->assertOk()->assertDontSee('0002');
        $this->actingAs($admin)->get('/inactive-groups')->assertOk()->assertSee('Norte');
        $this->actingAs($admin)->get('/groups')->assertOk()->assertDontSee('Norte');
        $this->actingAs($admin)->get('/inactive-summary')->assertOk()->assertSee('Grupos inactivos')->assertSee('1 eliminados de HikCentral');
        $this->actingAs($admin)->get('/logs-hikcentral')->assertOk()
            ->assertSee('RFID eliminados en HikCentral: 1')->assertSee('Grupos eliminados en HikCentral: 1');
        $this->expectExceptionMessage('eliminado de HikCentral');
        try {
            app(RfidService::class)->assign('0002', $manual->id, null, [], $admin);
        } catch (ValidationException $exception) {
            $this->runJob(manual: true);
            $this->assertNull($removedTag->fresh()->removed_at);
            $this->assertNull(Group::where('hikcentral_index_code', 'org-b')->value('removed_at'));
            throw new RuntimeException(collect($exception->errors())->flatten()->first());
        }
    }

    public function test_tls_pin_must_be_a_sha256_public_key_fingerprint(): void
    {
        $admin = User::factory()->create()->assignRole('Administrador');
        Livewire::actingAs($admin)->test(Workspace::class, ['section' => 'integrations'])
            ->set('hikcentralTlsPin', 'no-es-una-huella')->call('saveHikcentral')->assertHasErrors('hikcentralTlsPin')
            ->set('hikcentralTlsPin', 'sha256//3cOPMZK2JOX0Trw2XB6CiLnJzzyFcg/XGqCYn0EJgUg=')->call('saveHikcentral')->assertHasNoErrors();
        $this->assertDatabaseHas('settings', ['key' => 'hikcentral_tls_pin', 'value' => 'sha256//3cOPMZK2JOX0Trw2XB6CiLnJzzyFcg/XGqCYn0EJgUg=']);
    }

    public function test_vehicle_group_hides_its_records_and_turns_their_cards_into_vehicle_tags(): void
    {
        $admin = User::factory()->create()->assignRole('Administrador');
        $fleet = Group::create(['source' => 'hikcentral', 'hikcentral_index_code' => '77', 'name' => 'VEHICULOS']);
        $trucks = Group::create(['source' => 'hikcentral', 'hikcentral_index_code' => '78', 'name' => 'CAMIONES', 'parent_id' => $fleet->id]);
        $staff = Group::create(['source' => 'hikcentral', 'hikcentral_index_code' => '10', 'name' => 'PLANTA']);
        $pickup = Person::create(['employee_number' => 'V-1', 'name' => 'abc-123', 'hikcentral_id' => 'veh-1', 'group_id' => $fleet->id]);
        $truck = Person::create(['employee_number' => 'V-2', 'name' => 'Camión 7', 'hikcentral_id' => 'veh-2', 'group_id' => $trucks->id]);
        $worker = Person::create(['employee_number' => '001', 'name' => 'Operador Uno', 'hikcentral_id' => 'per-1', 'group_id' => $staff->id]);
        $company = Vehicle::create(['plate' => 'ABC-123', 'description' => 'Pickup', 'ownership' => 'company']);
        Vehicle::create(['plate' => 'PER-1', 'description' => 'Sedán', 'ownership' => 'personal']);

        $settings = Livewire::actingAs($admin)->test(Workspace::class, ['section' => 'integrations'])
            ->set('hikcentralInactiveGroup', '77')->call('saveHikcentralInactiveGroup')->assertHasNoErrors()
            ->set('hikcentralVehicleGroup', '77')->call('saveHikcentralVehicleGroup')->assertHasErrors('hikcentralVehicleGroup')
            ->set('hikcentralInactiveGroup', '')->call('saveHikcentralInactiveGroup')->assertHasNoErrors();
        Person::query()->update(['active' => true]);
        $settings->call('saveHikcentralVehicleGroup')->assertHasNoErrors();
        $this->assertSame([false, false, true], [$pickup->fresh()->active, $truck->fresh()->active, $worker->fresh()->active]);
        $this->actingAs($admin)->get('/people')->assertOk()->assertSee('Operador Uno')->assertDontSee('abc-123')->assertDontSee('Camión 7');
        $this->get('/inactive-people')->assertOk()->assertDontSee('abc-123')->assertDontSee('Camión 7');

        HikCentralSync::query()->update(['enabled' => false]);
        HikCentralSync::findOrFail('cards')->update(['enabled' => true, 'configured_by' => $admin->id]);
        // Tags created in SmartGate take their kind from the group of their HikCentral holder.
        RfidTag::create(['number' => '7003']);
        RfidTag::create(['number' => '8001', 'for_vehicles' => true]);
        Http::fake([
            self::BASE.'/person/personList' => $this->listing([
                ['personId' => 'veh-1', 'personCode' => 'V-1', 'personName' => 'abc-123', 'orgIndexCode' => '77'],
                ['personId' => 'veh-2', 'personCode' => 'V-2', 'personName' => 'Camión 7', 'orgIndexCode' => '78'],
                ['personId' => 'per-1', 'personCode' => '001', 'personName' => 'Operador Uno', 'orgIndexCode' => '10'],
            ]),
            self::BASE.'/person/personCode/personInfo' => fn (Request $request) => Http::response(['code' => '0', 'data' => match ($request['personCode']) {
                'V-1' => ['personCode' => 'V-1', 'personId' => 'veh-1', 'cards' => [['cardNo' => '7001'], ['cardNo' => '7002']]],
                'V-2' => ['personCode' => 'V-2', 'personId' => 'veh-2', 'cards' => [['cardNo' => '7003']]],
                default => ['personCode' => '001', 'personId' => 'per-1', 'cards' => [['cardNo' => '8001']]],
            }]),
        ]);
        $this->runJob(manual: true);
        $this->runJob(manual: true);

        $this->assertSame(['7001', '7002', '7003'], RfidTag::where('for_vehicles', true)->orderBy('number')->pluck('number')->all());
        $this->assertFalse(RfidTag::where('number', '8001')->sole()->for_vehicles);
        $this->assertSame([[null, $company->id, '7001'], [null, $company->id, '7002'], [$worker->id, null, '8001']],
            RfidAssignment::with('tag')->orderBy('id')->get()->map(fn ($a) => [$a->person_id, $a->vehicle_id, $a->tag->number])->all());
        $latest = Activity::where('description', 'hikcentral.sync.completed')->latest('id')->first();
        $this->assertSame([0, 0], [$latest->getProperty('vehicle_tags'), $latest->getProperty('vehicle_assigned')]);
        $this->assertSame([3, 2], [Activity::where('description', 'hikcentral.sync.completed')->oldest('id')->first()->getProperty('vehicle_tags'),
            Activity::where('description', 'hikcentral.sync.completed')->oldest('id')->first()->getProperty('vehicle_assigned')]);

        try {
            app(RfidService::class)->assign('7002', $worker->id, null, [], $admin);
            $this->fail('Un tag de vehículo no debe asignarse a una persona sin vehículo.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('number', $exception->errors());
        }
        $this->actingAs($admin)->get('/rfid-tags')->assertOk()->assertSee('Para vehículos');
    }

    public function test_company_group_mapping_reassigns_exact_members_and_clears_only_automatic_assignments(): void
    {
        $admin = User::factory()->create()->assignRole('Administrador');
        $oldCompany = Company::create(['name' => 'Anterior', 'short_name' => 'ANT']);
        $company = Company::create(['name' => 'Empresa', 'short_name' => 'EMP']);
        $group = Group::create(['source' => 'hikcentral', 'hikcentral_index_code' => '10', 'name' => 'Planta']);
        $child = Group::create(['source' => 'hikcentral', 'hikcentral_index_code' => '11', 'name' => 'Subgrupo', 'parent_id' => $group->id]);
        $local = Group::create(['source' => 'local', 'external_id' => 999, 'name' => 'Local']);
        $removed = Group::create(['source' => 'hikcentral', 'hikcentral_index_code' => '12', 'name' => 'Eliminado', 'removed_at' => now()]);
        $member = Person::create(['employee_number' => 'A', 'name' => 'Persona singular', 'hikcentral_id' => 'a', 'hikcentral_org_code' => '10', 'company_id' => $oldCompany->id]);
        $subgroup = Person::create(['employee_number' => 'B', 'name' => 'Subgrupo', 'hikcentral_id' => 'b', 'hikcentral_org_code' => '11', 'company_id' => $oldCompany->id]);
        $manual = Person::create(['employee_number' => 'C', 'name' => 'Manual', 'company_id' => $company->id]);

        $component = Livewire::actingAs($admin)->test(Workspace::class, ['section' => 'companies'])
            ->call('editCompany', $company->id)->assertSee('Grupos de HikCentral')
            ->set('companyHikcentralGroupIds', [(string) $local->id])->call('saveCompany')->assertHasErrors('companyHikcentralGroupIds.0')
            ->set('companyHikcentralGroupIds', [(string) $removed->id])->call('saveCompany')->assertHasErrors('companyHikcentralGroupIds')
            ->set('companyHikcentralGroupIds', [(string) $group->id])->call('saveCompany')->assertHasNoErrors();
        $this->assertSame($company->id, $member->fresh()->company_id);
        $this->assertTrue($member->fresh()->company_from_hikcentral);
        $this->assertSame($oldCompany->id, $subgroup->fresh()->company_id);
        $role = Role::findByName('Operador', 'web');
        DB::table('company_role')->insert(['company_id' => $oldCompany->id, 'role_id' => $role->id]);
        $operator = User::factory()->create()->assignRole($role);
        $this->actingAs($operator)->get('/people')->assertOk()->assertDontSee('Persona singular');
        DB::table('company_role')->where('company_id', $oldCompany->id)->where('role_id', $role->id)->delete();
        DB::table('company_role')->insert(['company_id' => $company->id, 'role_id' => $role->id]);
        $this->get('/people')->assertOk()->assertSee('Persona singular');
        $this->actingAs($admin);

        $component->call('editCompany', $oldCompany->id)->set('companyHikcentralGroupIds', [(string) $group->id])
            ->call('saveCompany')->assertHasErrors('companyHikcentralGroupIds.0')
            ->call('editCompany', $company->id)->set('companyHikcentralGroupIds', [(string) $group->id, (string) $child->id])
            ->call('saveCompany')->assertHasNoErrors();
        $this->assertSame($company->id, $member->fresh()->company_id);
        $this->assertSame($company->id, $subgroup->fresh()->company_id);
        $component->call('editCompany', $company->id)->set('companyHikcentralGroupIds', [(string) $child->id])
            ->call('saveCompany')->assertHasNoErrors();
        $this->assertNull($member->fresh()->company_id);
        $this->assertFalse($member->fresh()->company_from_hikcentral);
        $this->assertSame($company->id, $subgroup->fresh()->company_id);
        $this->assertSame($company->id, $manual->fresh()->company_id);

        Livewire::actingAs($admin)->test(Workspace::class, ['section' => 'people'])
            ->call('editPerson', $subgroup->id)->assertSet('personCompanyManaged', true)
            ->set('personCompanyId', (string) $oldCompany->id)->call('savePerson')->assertHasErrors('personCompanyId');
        $component->call('editCompany', $company->id)->set('companyHikcentralGroupIds', [])
            ->call('saveCompany')->assertHasNoErrors();
        $this->assertNull($subgroup->fresh()->company_id);
        $this->assertSame($company->id, $manual->fresh()->company_id);

        $component->call('editCompany', $company->id)->set('companyHikcentralGroupIds', [(string) $child->id])
            ->call('saveCompany')->assertHasNoErrors()->call('deleteCompany', $company->id);
        $this->assertNull($subgroup->fresh()->company_id);
        $this->assertFalse($subgroup->fresh()->company_from_hikcentral);
    }

    public function test_company_assignment_follows_hikcentral_person_and_group_syncs(): void
    {
        $alpha = Company::create(['name' => 'Alfa', 'short_name' => 'AL']);
        $beta = Company::create(['name' => 'Beta', 'short_name' => 'BE']);
        $groupA = Group::create(['source' => 'hikcentral', 'hikcentral_index_code' => '10', 'name' => 'Alfa']);
        $groupA2 = Group::create(['source' => 'hikcentral', 'hikcentral_index_code' => '11', 'name' => 'Alfa 2']);
        $groupB = Group::create(['source' => 'hikcentral', 'hikcentral_index_code' => '20', 'name' => 'Beta']);
        $local = Group::create(['source' => 'local', 'external_id' => 999, 'name' => 'Local']);
        $alpha->hikcentralGroups()->attach([$groupA->id, $groupA2->id]);
        $beta->hikcentralGroups()->attach($groupB);
        $person = Person::create(['employee_number' => '001', 'name' => 'Persona', 'hikcentral_id' => 'id-001', 'group_id' => $local->id]);
        $manual = Person::create(['employee_number' => '002', 'name' => 'Manual', 'hikcentral_id' => 'id-002', 'company_id' => $alpha->id]);
        $row = ['personId' => 'id-001', 'personCode' => '001', 'personName' => 'Persona'];
        Http::fake([
            self::BASE.'/org/orgList' => $this->listing([
                ['orgIndexCode' => '10', 'orgName' => 'Alfa', 'parentOrgIndexCode' => '0'],
                ['orgIndexCode' => '11', 'orgName' => 'Alfa 2', 'parentOrgIndexCode' => '0'],
                ['orgIndexCode' => '20', 'orgName' => 'Beta', 'parentOrgIndexCode' => '0'],
            ]),
            self::BASE.'/person/personList' => Http::sequence()
                ->pushResponse($this->listing([array_merge($row, ['orgIndexCode' => '10'])]))
                ->pushResponse($this->listing([array_merge($row, ['orgIndexCode' => '11'])]))
                ->pushResponse($this->listing([array_merge($row, ['orgIndexCode' => '20'])]))
                ->pushResponse($this->listing([$row]))
                ->pushResponse($this->listing([
                    array_merge($row, ['orgIndexCode' => 'unmapped']),
                    ['personId' => 'id-002', 'personCode' => '002', 'personName' => 'Manual', 'orgIndexCode' => 'unmapped'],
                ])),
        ]);

        app(SyncHikCentralDirectory::class)->groups();
        $this->assertSame($alpha->id, $person->fresh()->company_id);
        $this->assertSame($local->id, $person->fresh()->group_id);
        app(ImportPeople::class)->run();
        $this->assertSame($alpha->id, $person->fresh()->company_id);
        $this->assertTrue($person->fresh()->company_from_hikcentral);
        app(ImportPeople::class)->run();
        $this->assertSame($beta->id, $person->fresh()->company_id);
        app(ImportPeople::class)->run();
        $this->assertSame($beta->id, $person->fresh()->company_id);
        app(ImportPeople::class)->run();
        $this->assertNull($person->fresh()->company_id);
        $this->assertFalse($person->fresh()->company_from_hikcentral);
        $this->assertSame($alpha->id, $manual->fresh()->company_id);
    }

    public function test_administrator_can_create_a_company_with_multiple_hikcentral_groups(): void
    {
        $admin = User::factory()->create()->assignRole('Administrador');
        $first = Group::create(['source' => 'hikcentral', 'hikcentral_index_code' => '10', 'name' => 'Planta']);
        $second = Group::create(['source' => 'hikcentral', 'hikcentral_index_code' => '20', 'name' => 'Oficina']);
        $person = Person::create(['employee_number' => '001', 'name' => 'Persona', 'hikcentral_id' => 'id-001', 'hikcentral_org_code' => '20']);

        Livewire::actingAs($admin)->test(Workspace::class, ['section' => 'companies'])
            ->call('createCompany')->set('name', 'Empresa')->set('companyShortName', 'EMP')
            ->set('companyHikcentralGroupIds', [(string) $first->id, (string) $second->id])
            ->call('saveCompany')->assertHasNoErrors()->assertSee('Planta')->assertSee('Oficina');

        $company = Company::where('short_name', 'EMP')->sole();
        $this->assertEqualsCanonicalizing([$first->id, $second->id], $company->hikcentralGroups()->pluck('groups.id')->all());
        $this->assertSame($company->id, $person->fresh()->company_id);
    }

    public function test_company_group_selector_hides_configured_vehicle_and_inactive_groups_without_changing_existing_links(): void
    {
        $admin = User::factory()->create()->assignRole('Administrador');
        $company = Company::create(['name' => 'Empresa', 'short_name' => 'EMP']);
        $vehicle = Group::create(['source' => 'hikcentral', 'hikcentral_index_code' => '0', 'name' => 'Vehículos']);
        $inactive = Group::create(['source' => 'hikcentral', 'hikcentral_index_code' => '20', 'name' => 'Bajas']);
        $child = Group::create(['source' => 'hikcentral', 'hikcentral_index_code' => '21', 'name' => 'Subgrupo', 'parent_id' => $inactive->id]);
        $other = Group::create(['source' => 'hikcentral', 'hikcentral_index_code' => '30', 'name' => 'Personal']);
        $company->hikcentralGroups()->attach([$vehicle->id, $other->id]);

        $component = Livewire::actingAs($admin)->test(Workspace::class, ['section' => 'companies'])
            ->call('createCompany')
            ->assertViewHas('companyHikcentralGroups', fn ($groups) => $groups->count() === 4);
        Settings::put([
            ApplyGroupStatus::HIKCENTRAL_VEHICLE_SETTING => '0',
            ApplyGroupStatus::HIKCENTRAL_SETTING => '20',
        ]);
        $component->call('$refresh')
            ->assertViewHas('companyHikcentralGroups', fn ($groups) => $groups->modelKeys() === [$other->id, $child->id])
            ->assertDontSeeHtml('wire:model="companyHikcentralGroupIds" value="'.$vehicle->id.'"')
            ->assertDontSeeHtml('wire:model="companyHikcentralGroupIds" value="'.$inactive->id.'"')
            ->assertSeeHtml('wire:model="companyHikcentralGroupIds" value="'.$child->id.'"')
            ->call('editCompany', $company->id)
            ->assertViewHas('companyHikcentralGroups', fn ($groups) => $groups->modelKeys() === [$other->id, $child->id])
            ->set('name', 'Empresa editada')->call('saveCompany')->assertHasNoErrors();
        $this->assertEqualsCanonicalizing([$vehicle->id, $other->id], $company->hikcentralGroups()->pluck('groups.id')->all());

        Settings::put([ApplyGroupStatus::HIKCENTRAL_SETTING => null]);
        $component->call('createCompany')
            ->assertViewHas('companyHikcentralGroups', fn ($groups) => $groups->modelKeys() === [$inactive->id, $other->id, $child->id]);
        Settings::put([
            ApplyGroupStatus::HIKCENTRAL_VEHICLE_SETTING => null,
            ApplyGroupStatus::HIKCENTRAL_SETTING => '20',
        ]);
        $component->call('$refresh')
            ->assertViewHas('companyHikcentralGroups', fn ($groups) => $groups->modelKeys() === [$other->id, $child->id, $vehicle->id]);
    }

    public function test_company_group_mapping_cannot_be_changed_by_a_non_admin(): void
    {
        $company = Company::create(['name' => 'Empresa', 'short_name' => 'EMP']);
        $group = Group::create(['source' => 'hikcentral', 'hikcentral_index_code' => '10', 'name' => 'Planta']);
        $other = Group::create(['source' => 'hikcentral', 'hikcentral_index_code' => '11', 'name' => 'Otro']);
        $company->hikcentralGroups()->attach($group);
        DB::table('company_role')->insert(['company_id' => $company->id, 'role_id' => Role::findByName('Operador', 'web')->id]);
        $operator = User::factory()->create()->assignRole('Operador')->givePermissionTo('companies.edit');

        Livewire::actingAs($operator)->test(Workspace::class, ['section' => 'companies'])
            ->call('editCompany', $company->id)->assertDontSee('Grupos de HikCentral (opcional)')
            ->set('name', 'Empresa editada')->call('saveCompany')->assertHasNoErrors()
            ->call('editCompany', $company->id)
            ->set('companyHikcentralGroupIds', [(string) $other->id])->call('saveCompany')->assertForbidden();
        $this->assertSame([$group->id], $company->hikcentralGroups()->pluck('groups.id')->all());
    }

    public function test_people_import_creates_vehicles_in_the_configured_group_and_subgroups_without_overwriting_local_data(): void
    {
        $fleet = Group::create(['source' => 'hikcentral', 'hikcentral_index_code' => '77', 'name' => 'Vehículos']);
        Group::create(['source' => 'hikcentral', 'hikcentral_index_code' => '78', 'name' => 'Camiones', 'parent_id' => $fleet->id]);
        Settings::put([ApplyGroupStatus::HIKCENTRAL_VEHICLE_SETTING => '77']);
        $localGroup = Group::create(['source' => 'local', 'name' => 'Grupo local']);
        Person::create(['employee_number' => 'V-1', 'name' => 'Anterior', 'hikcentral_id' => 'veh-1', 'group_id' => $localGroup->id]);
        $existing = Vehicle::create(['plate' => 'EXIST-1', 'description' => 'Conservar', 'model' => 'Local', 'ownership' => 'personal']);
        $rows = [
            ['personId' => 'veh-1', 'personCode' => 'V-1', 'personName' => 'abc-123 Hilux', 'personGivenName' => ' abc-123 ', 'personFamilyName' => 'Hilux', 'orgIndexCode' => '77'],
            ['personId' => 'veh-2', 'personCode' => 'V-2', 'personName' => ' xyz-99 ', 'orgIndexCode' => '78'],
            ['personId' => 'veh-3', 'personCode' => 'V-3', 'personName' => 'exist-1', 'orgIndexCode' => '77'],
            ['personId' => 'staff', 'personCode' => '001', 'personName' => 'Empleado', 'orgIndexCode' => '10'],
        ];
        Http::fake([self::BASE.'/person/personList' => $this->listing($rows)]);
        $import = app(ImportPeople::class);
        $import->run();
        $import->run();

        $this->assertDatabaseCount('vehicles', 3);
        $this->assertDatabaseHas('vehicles', ['hikcentral_person_id' => 'veh-1', 'plate' => 'ABC-123', 'model' => 'Hilux', 'ownership' => null, 'company_id' => null, 'active' => true]);
        $this->assertDatabaseHas('vehicles', ['hikcentral_person_id' => 'veh-2', 'plate' => 'XYZ-99', 'model' => null, 'ownership' => null]);
        $this->assertSame(['veh-3', 'Conservar', 'Local', 'personal'], array_values($existing->fresh()->only(['hikcentral_person_id', 'description', 'model', 'ownership'])));
        $this->assertFalse(Person::where('hikcentral_id', 'veh-1')->sole()->active);
        $this->assertSame($fleet->id, Person::where('hikcentral_id', 'veh-1')->sole()->group_id);
        $this->assertTrue(Person::where('hikcentral_id', 'staff')->sole()->active);
        $admin = User::factory()->create()->assignRole('Administrador');
        $operator = User::factory()->create()->assignRole('Operador');
        $this->actingAs($admin)->get('/vehicles')->assertOk()->assertSee('ABC-123')->assertSee('XYZ-99');
        $this->actingAs($operator)->get('/vehicles')->assertOk()->assertDontSee('ABC-123')->assertDontSee('XYZ-99');
        $this->actingAs($admin)->get('/people')->assertOk()->assertDontSee('abc-123')->assertSee('Empleado');
    }

    public function test_vehicle_cards_from_hikcentral_are_assigned_without_a_person_and_revocations_are_respected(): void
    {
        $admin = User::factory()->create()->assignRole('Administrador');
        $fleet = Group::create(['source' => 'hikcentral', 'hikcentral_index_code' => '77', 'name' => 'Vehículos']);
        Settings::put([ApplyGroupStatus::HIKCENTRAL_VEHICLE_SETTING => '77']);
        Person::create(['employee_number' => 'V-1', 'name' => 'PERSONAL-1', 'hikcentral_id' => 'veh-1', 'group_id' => $fleet->id]);
        Person::create(['employee_number' => 'V-2', 'name' => 'LEGACY-1', 'hikcentral_id' => 'veh-2', 'group_id' => $fleet->id]);
        $tag = RfidTag::create(['number' => '000101']);
        $personal = Vehicle::create(['plate' => 'PERSONAL-1', 'description' => 'Personal', 'ownership' => 'personal', 'hikcentral_person_id' => 'veh-1', 'hikcentral_rfid_tag_id' => $tag->id]);
        $legacy = Vehicle::create(['plate' => 'LEGACY-1', 'description' => 'Sin clasificar', 'hikcentral_person_id' => 'veh-2']);
        Http::fake([
            self::BASE.'/person/personList' => $this->listing([
                ['personId' => 'veh-1', 'personCode' => 'V-1', 'personName' => 'PERSONAL-1', 'orgIndexCode' => '77'],
                ['personId' => 'veh-2', 'personCode' => 'V-2', 'personName' => 'LEGACY-1', 'orgIndexCode' => '77'],
            ]),
            self::BASE.'/person/personCode/personInfo' => fn (Request $request) => Http::response(['code' => '0', 'data' => [
                'personCode' => $request['personCode'],
                'personId' => $request['personCode'] === 'V-1' ? 'veh-1' : 'veh-2',
                'cards' => [['cardNo' => $request['personCode'] === 'V-1' ? '000101' : '000102']],
            ]]),
        ]);
        $directory = app(SyncHikCentralDirectory::class);
        $this->assertSame(2, $directory->cards($admin)['vehicle_assigned']);
        $this->assertDatabaseHas('rfid_assignments', ['vehicle_id' => $personal->id, 'person_id' => null, 'rfid_tag_id' => $tag->id, 'revoked_at' => null]);
        $this->assertDatabaseHas('rfid_assignments', ['vehicle_id' => $legacy->id, 'person_id' => null, 'rfid_tag_id' => RfidTag::where('number', '000102')->sole()->id, 'revoked_at' => null]);
        $this->assertSame(0, $directory->cards($admin)['vehicle_assigned']);
        app(RfidService::class)->revoke(RfidAssignment::where('vehicle_id', $personal->id)->sole()->id);
        $this->assertSame(0, $directory->cards($admin)['vehicle_assigned']);
        $this->assertDatabaseMissing('rfid_assignments', ['vehicle_id' => $personal->id, 'revoked_at' => null]);
        $this->assertDatabaseCount('rfid_assignments', 2);
    }

    public function test_groups_sync_imports_already_linked_people_after_a_vehicle_group_is_selected(): void
    {
        $fleet = Group::create(['source' => 'hikcentral', 'hikcentral_index_code' => '77', 'name' => 'Vehículos']);
        Person::create(['employee_number' => 'V-1', 'name' => 'abc-123', 'hikcentral_id' => 'veh-1']);
        Settings::put([ApplyGroupStatus::HIKCENTRAL_VEHICLE_SETTING => $fleet->hikcentral_index_code]);
        Http::fake([
            self::BASE.'/org/orgList' => $this->listing([['orgIndexCode' => '77', 'orgName' => 'Vehículos']]),
            self::BASE.'/person/personList' => $this->listing([['personId' => 'veh-1', 'personCode' => 'V-1', 'personName' => 'abc-123', 'orgIndexCode' => '77']]),
        ]);
        app(SyncHikCentralDirectory::class)->groups();
        $this->assertDatabaseHas('vehicles', ['plate' => 'ABC-123', 'hikcentral_person_id' => 'veh-1']);
        $this->assertFalse(Person::where('hikcentral_id', 'veh-1')->sole()->active);
    }

    public function test_vehicle_import_does_not_restore_deleted_vehicles_by_identity_or_plate(): void
    {
        Group::create(['source' => 'hikcentral', 'hikcentral_index_code' => '77', 'name' => 'Vehículos']);
        Settings::put([ApplyGroupStatus::HIKCENTRAL_VEHICLE_SETTING => '77']);
        $byId = Vehicle::create(['plate' => 'OLD-1', 'description' => 'Eliminado', 'hikcentral_person_id' => 'veh-1']);
        $byPlate = Vehicle::create(['plate' => 'OLD-2', 'description' => 'Eliminado']);
        $byId->delete();
        $byPlate->delete();
        Http::fake([self::BASE.'/person/personList' => $this->listing([
            ['personId' => 'veh-1', 'personCode' => 'V-1', 'personName' => 'OLD-1', 'orgIndexCode' => '77'],
            ['personId' => 'veh-2', 'personCode' => 'V-2', 'personName' => 'OLD-2', 'orgIndexCode' => '77'],
        ])]);

        app(ImportPeople::class)->run();
        $this->assertSame(0, Vehicle::count());
        $this->assertDatabaseCount('vehicles', 2);
        $this->assertSoftDeleted('vehicles', ['id' => $byId->id]);
        $this->assertSoftDeleted('vehicles', ['id' => $byPlate->id]);
    }

    public function test_vehicle_import_refuses_conflicting_hikcentral_identity(): void
    {
        Group::create(['source' => 'hikcentral', 'hikcentral_index_code' => '77', 'name' => 'Vehículos']);
        Settings::put([ApplyGroupStatus::HIKCENTRAL_VEHICLE_SETTING => '77']);
        Vehicle::create(['plate' => 'ABC-123', 'description' => 'Conservar', 'hikcentral_person_id' => 'another-id']);
        Http::fake([self::BASE.'/person/personList' => $this->listing([
            ['personId' => 'veh-1', 'personCode' => 'V-1', 'personName' => 'abc-123', 'orgIndexCode' => '77'],
        ])]);
        try {
            app(ImportPeople::class)->run();
            $this->fail('A conflicting vehicle identity must stop the import.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('otra persona de HikCentral', $exception->getMessage());
        }
        $this->assertDatabaseCount('vehicles', 1);
        $this->assertDatabaseHas('vehicles', ['plate' => 'ABC-123', 'hikcentral_person_id' => 'another-id', 'description' => 'Conservar']);
        $this->assertDatabaseMissing('people', ['hikcentral_id' => 'veh-1']);
    }

    private function listing(array $rows): PromiseInterface
    {
        return Http::response(['code' => '0', 'data' => ['total' => count($rows), 'list' => $rows]]);
    }

    public function test_devices_sync_into_a_catalog_and_are_only_added_manually(): void
    {
        HikCentralSync::findOrFail('people')->update(['enabled' => false]);
        HikCentralSync::findOrFail('devices')->update(['enabled' => true]);
        $devices = [
            ['acsDevIndexCode' => '37', 'acsDevName' => 'PORTON', 'acsDevIp' => '10.0.0.1', 'acsDevPort' => '8000', 'treatyType' => 'hiksdk_net', 'acsDevCode' => 'DS-K1T341CMFW20240702V030315ENFV5800457', 'status' => 1],
            ['acsDevIndexCode' => '38', 'acsDevName' => 'BODEGA', 'acsDevIp' => '10.0.0.2', 'acsDevPort' => '8000', 'treatyType' => 'hiksdk_net', 'acsDevCode' => null, 'status' => 2],
        ];
        Http::fake([self::BASE.'/acsDevice/acsDeviceList' => Http::sequence()
            ->push(['code' => '0', 'data' => ['total' => 2, 'list' => $devices]])
            ->push(['code' => '0', 'data' => ['total' => 1, 'list' => [['status' => 2, 'acsDevIp' => '10.0.0.9'] + $devices[0]]]])]);

        $this->runJob(manual: true);
        $this->assertSame(0, Device::count());
        $this->assertDatabaseHas('activity_log', ['description' => 'hikcentral.sync.completed', 'properties->resource' => 'devices', 'properties->pending' => 2]);

        $admin = User::factory()->create()->assignRole('Administrador');
        $entry = HikCentralDevice::where('index_code', '37')->firstOrFail();
        Livewire::actingAs($admin)->test(Workspace::class, ['section' => 'devices'])
            ->assertSee('PORTON')->assertSee('BODEGA')
            ->call('addHikcentralDevice', $entry->id)->assertHasNoErrors()
            ->assertSet('editingId', Device::sole()->id)
            ->call('addHikcentralDevice', $entry->id)->assertHasErrors('device');
        $device = Device::sole();
        $this->assertSame(['hikcentral', 37, 'PORTON', 'DS-K1T341CMFW', true, false, false], [$device->source, $device->external_id, $device->name, $device->model, $device->online, $device->read_enabled, $device->write_enabled]);

        $this->runJob(manual: true);
        $this->assertSame(['10.0.0.9', false], [$device->fresh()->ip_address, $device->fresh()->online]);
        $this->assertDatabaseMissing('hikcentral_devices', ['index_code' => '38']);
        $this->assertSame(1, Device::count());

        $device->update(['username' => 'admin', 'password' => 'secret']);
        $component = Livewire::actingAs($admin)->test(Workspace::class, ['section' => 'devices'])
            ->call('deleteDevice', $device->id)->assertHasNoErrors()->assertSee('Agregar');
        $this->assertSame(0, Device::count());
        $this->assertNull($entry->fresh()->device_id);
        $this->assertDatabaseHas('activity_log', ['description' => 'deleted', 'subject_type' => $device->getMorphClass(), 'subject_id' => $device->id]);
        $this->assertStringNotContainsString('secret', Activity::where('description', 'deleted')->latest('id')->first()->properties->toJson());

        $component->call('addHikcentralDevice', $entry->id)->assertHasNoErrors();
        $again = Device::sole();
        Movement::create(['device_id' => $again->id, 'external_id' => 'x:1', 'event_type' => '1', 'direction' => 'entry', 'location' => 'Caseta',
            'occurred_at' => now(), 'received_at' => now(), 'payload' => []]);
        $component->call('deleteDevice', $again->id)->assertHasErrors('device');
        $this->assertSame([1, $again->id], [Device::count(), $entry->fresh()->device_id]);
    }

    public function test_events_are_read_only_for_doors_of_added_devices_and_recorded_once(): void
    {
        HikCentralSync::findOrFail('people')->update(['enabled' => false]);
        HikCentralSync::findOrFail('events')->update(['enabled' => true]);
        $person = Person::create(['employee_number' => '31368', 'name' => 'Juan', 'hikcentral_id' => '2187']);
        $device = Device::create(['source' => 'hikcentral', 'name' => 'PORTON', 'model' => 'DS-K1T341CMFW', 'location' => 'Caseta', 'direction' => 'entry']);
        HikCentralDevice::create(['index_code' => '37', 'name' => 'PORTON'])->device()->associate($device)->save();
        HikCentralDevice::create(['index_code' => '38', 'name' => 'PENDIENTE']);
        $event = ['eventId' => '-1', 'eventType' => 196893, 'eventTime' => now()->subMinutes(30)->toIso8601String(), 'personId' => '2187',
            'personName' => 'Juan', 'doorName' => 'Porton_Door_1', 'doorIndexCode' => '54', 'cardNo' => '18446744073609552620',
            'readerIndexCode' => '43', 'readerName' => 'Porton-Salida', 'picUri' => 'Vsm://interno'];
        Http::fake([
            self::BASE.'/acsDoor/acsDoorList' => $this->listing([
                ['doorIndexCode' => '54', 'acsDevIndexCode' => '37', 'doorName' => 'Porton_Door_1'],
                ['doorIndexCode' => '60', 'acsDevIndexCode' => '38', 'doorName' => 'Pendiente_Door_1'],
            ]),
            'https://hikcentral.example/artemis/api/acs/v1/door/events' => fn (Request $request) => match ($request['eventType']) {
                196893 => $this->listing([$event]),
                197127 => Http::response(['code' => '2', 'msg' => 'Incorrect request parameter. [eventType parameter error]', 'data' => '']),
                default => Http::response(['code' => '0', 'msg' => 'Success', 'data' => ['total' => 0, 'pageNo' => 1, 'pageSize' => 100]]),
            },
        ]);

        $this->runJob(manual: true);
        $this->runJob(manual: true);

        $movement = Movement::sole();
        $this->assertSame([$device->id, $person->id, '31368', '196893', 'exit', 'Caseta · Porton_Door_1', '18446744073609552620'],
            [$movement->device_id, $movement->person_id, $movement->employee_number, $movement->event_type, $movement->direction, $movement->location, $movement->card_number]);
        $this->assertSame(['43', 'Porton-Salida', '54', 'Porton_Door_1', 'exit'], array_values($movement->reader->only(['external_id', 'name', 'door_index_code', 'door_name', 'direction'])));
        $this->assertArrayNotHasKey('picUri', $movement->payload);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/door/events') && $request['doorIndexCodes'] === ['54']
            && in_array($request['eventType'], HikCentralEventTypes::DEFAULT, true) && ! $request->hasHeader('userId'));
        Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/door/events') && in_array('60', $request['doorIndexCodes'], true));
        $this->assertNotNull(HikCentralSync::findOrFail('events')->synced_until);
        $this->assertSame([1, [197127]], [Activity::where('description', 'hikcentral.sync.completed')->latest('id')->first()->getProperty('rejected'),
            Activity::where('description', 'hikcentral.sync.completed')->latest('id')->first()->getProperty('rejected_types')]);
        $admin = User::factory()->create()->assignRole('Administrador');
        Livewire::actingAs($admin)->test(Workspace::class, ['section' => 'movements'])->assertSee('Rostro autorizado');
    }

    public function test_events_catch_up_rereads_from_start_of_previous_day_and_only_when_automatic(): void
    {
        HikCentralSync::findOrFail('people')->update(['enabled' => true, 'interval_minutes' => 0]);
        HikCentralSync::findOrFail('events')->update(['enabled' => true, 'interval_minutes' => 0]);
        $device = Device::create(['source' => 'hikcentral', 'name' => 'PORTON', 'model' => 'DS-K1T341CMFW', 'location' => 'Caseta', 'direction' => 'entry']);
        HikCentralDevice::create(['index_code' => '37', 'name' => 'PORTON'])->device()->associate($device)->save();
        $this->travelTo('2026-12-15 05:59:00'); // 23:59 of 2026-12-14 in America/Mexico_City
        Settings::put(['timezone' => 'America/Mexico_City']);
        $sync = HikCentralSync::findOrFail('events');
        $sync->update(['synced_until' => now()->subMinutes(5)]);
        Http::fake([
            self::BASE.'/acsDoor/acsDoorList' => $this->listing([['doorIndexCode' => '54', 'acsDevIndexCode' => '37', 'doorName' => 'Porton_Door_1']]),
            'https://hikcentral.example/artemis/api/acs/v1/door/events' => Http::response(['code' => '0', 'msg' => 'Success', 'data' => ['total' => 0, 'pageNo' => 1, 'pageSize' => 100]]),
        ]);

        Queue::fake();
        SyncHikCentral::dispatchEventsCatchUp(1);
        Queue::assertNothingPushed();
        $sync->update(['interval_minutes' => 60]);
        SyncHikCentral::dispatchEventsCatchUp(1);
        Queue::assertPushed(SyncHikCentral::class, fn (SyncHikCentral $job) => $job->catchUpDays === 1 && ! $job->manual);

        app()->call([new SyncHikCentral(catchUpDays: 1), 'handle']);

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/door/events') && $request['startTime'] === '2026-12-13T00:00:00-06:00');
        Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/person/personList'));
        $this->assertTrue(HikCentralSync::findOrFail('events')->synced_until->gt($sync->synced_until));
        $this->assertSame(1, Activity::where('description', 'hikcentral.sync.completed')->where('properties->catch_up_days', 1)->count());
        $this->assertSame(['sync', 'catch-up'], [(new SyncHikCentral)->uniqueId(), (new SyncHikCentral(catchUpDays: 7))->uniqueId()]);
    }

    public function test_new_vehicles_are_confirmed_in_hikcentral_and_edits_do_not_export(): void
    {
        $admin = User::factory()->create()->assignRole('Administrador');
        $company = Company::create(['name' => 'Transportes', 'short_name' => 'TR']);
        $this->configureVehicleExport();
        Http::fake([
            self::BASE.'/person/personList' => $this->listing([]),
            self::BASE.'/person/single/add' => Http::sequence()
                ->push(['code' => '0', 'msg' => 'Success', 'data' => 'remote-personal'])
                ->push(['code' => '0', 'msg' => 'Success', 'data' => 'remote-company']),
        ]);
        foreach (['personal', 'company'] as $ownership) {
            $component = $this->vehicleForm($admin, ' abc-'.$ownership.' ')
                ->set('vehicleOwnership', $ownership)
                ->set('vehicleCompanyId', $ownership === 'company' ? (string) $company->id : '')
                ->call('saveVehicle')->assertHasNoErrors()->assertSet('showVehicleModal', false);
            $vehicle = Vehicle::where('plate', 'ABC-'.strtoupper($ownership))->firstOrFail();
            $this->assertSame('remote-'.$ownership, $vehicle->hikcentral_person_id);
            $this->assertDatabaseHas('rfid_assignments', [
                'vehicle_id' => $vehicle->id,
                'person_id' => null,
                'rfid_tag_id' => $vehicle->hikcentral_rfid_tag_id,
                'active_tag_id' => $vehicle->hikcentral_rfid_tag_id,
                'revoked_at' => null,
            ]);
            $component->call('editVehicle', $vehicle->id)->set('vehicleModel', 'Corolla')
                ->call('saveVehicle')->assertHasNoErrors();
            $this->assertSame('Corolla', $vehicle->fresh()->model);
        }
        Http::assertSentCount(4);
        foreach (['PERSONAL', 'COMPANY'] as $ownership) {
            Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/person/single/add')
                && $request->hasHeader('userId', 'api-user')
                && $request['personCode'] === 'ABC-'.$ownership
                && $request['personGivenName'] === 'ABC-'.$ownership
                && $request['personFamilyName'] === 'Hilux'
                && $request['orgIndexCode'] === '77'
                && $request['gender'] === 0
                && $request['beginTime'] === now()->toIso8601String()
                && $request['endTime'] === now()->addYears(10)->toIso8601String()
                && $request['cards'] === [['cardNo' => $ownership === 'PERSONAL' ? '000123' : '000124']]
                && ! isset($request['faces']));
        }
    }

    public function test_vehicle_export_rejection_keeps_form_and_removes_uploaded_photo(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create()->assignRole('Administrador');
        $this->configureVehicleExport();
        Http::fake([
            self::BASE.'/person/personList' => $this->listing([]),
            self::BASE.'/person/single/add' => Http::response(['code' => '2', 'msg' => 'Rejected', 'data' => '']),
        ]);
        $this->vehicleForm($admin)->set('vehiclePhoto', UploadedFile::fake()->image('vehicle.jpg'))
            ->call('saveVehicle')->assertHasErrors('hikcentral')->assertSet('showVehicleModal', true);
        $this->assertDatabaseCount('vehicles', 0);
        $this->assertSame([], Storage::disk('local')->allFiles('vehicles'));
        $this->assertDatabaseHas('activity_log', ['description' => 'hikcentral.vehicle.failed']);
    }

    public function test_vehicle_export_requires_a_nonempty_string_person_id(): void
    {
        $admin = User::factory()->create()->assignRole('Administrador');
        $this->configureVehicleExport();
        Http::fake([
            self::BASE.'/person/personList' => $this->listing([]),
            self::BASE.'/person/single/add' => Http::sequence()
                ->push(['code' => '0', 'data' => ['personId' => 'wrong-shape']])
                ->push(['code' => '0', 'data' => ' '])
                ->push(['code' => '0']),
        ]);
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $this->vehicleForm($admin)->call('saveVehicle')->assertHasErrors('hikcentral');
        }
        $this->assertDatabaseCount('vehicles', 0);
    }

    public function test_vehicle_export_requires_group_and_user_before_sending_requests(): void
    {
        $admin = User::factory()->create()->assignRole('Administrador');
        $this->vehicleForm($admin)->call('saveVehicle')->assertHasErrors('hikcentral');
        $this->configureVehicleExport();
        config(['hikvision.hikcentral.user_id' => null]);
        $this->vehicleForm($admin)->call('saveVehicle')->assertHasErrors('hikcentral');
        config(['hikvision.hikcentral.user_id' => 'api-user']);
        Group::where('hikcentral_index_code', '77')->update(['removed_at' => now()]);
        $this->vehicleForm($admin)->call('saveVehicle')->assertHasErrors('hikcentral');
        Http::assertNothingSent();
        $this->assertDatabaseCount('vehicles', 0);
    }

    public function test_vehicle_export_retry_reuses_only_a_matching_remote_person(): void
    {
        $admin = User::factory()->create()->assignRole('Administrador');
        $this->configureVehicleExport();
        $person = ['personId' => 'already-created', 'personCode' => 'ABC-123',
            'personGivenName' => 'ABC-123', 'personFamilyName' => 'Hilux', 'orgIndexCode' => '77'];
        Http::fake([
            self::BASE.'/person/personList' => $this->listing([$person]),
            self::BASE.'/person/personCode/personInfo' => Http::response(['code' => '0', 'data' => [
                'personId' => 'already-created', 'personCode' => 'ABC-123', 'cards' => [['cardNo' => '000123']],
            ]]),
        ]);
        $this->vehicleForm($admin)->call('saveVehicle')->assertHasNoErrors();
        $this->assertDatabaseHas('vehicles', ['plate' => 'ABC-123', 'hikcentral_person_id' => 'already-created']);
        Http::assertSentCount(2);

        Http::fake([
            self::BASE.'/person/personList' => $this->listing([array_replace($person, ['personCode' => 'ABC-999', 'orgIndexCode' => 'another-group'])]),
        ]);
        $this->vehicleForm($admin, 'ABC-999')->call('saveVehicle')->assertHasErrors('hikcentral');
        $this->assertDatabaseCount('vehicles', 1);
        Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/person/single/add'));
    }

    public function test_vehicle_export_connection_failure_does_not_save_or_expose_remote_details(): void
    {
        $admin = User::factory()->create()->assignRole('Administrador');
        $this->configureVehicleExport();
        Http::fake([
            self::BASE.'/person/personList' => $this->listing([]),
            self::BASE.'/person/single/add' => Http::failedConnection('sensitive-connection-detail'),
        ]);
        $this->vehicleForm($admin)->call('saveVehicle')->assertHasErrors('hikcentral')
            ->assertDontSee('sensitive-connection-detail')->assertSet('showVehicleModal', true);
        $this->assertDatabaseCount('vehicles', 0);
    }

    public function test_admin_can_save_vehicle_export_user_id_without_changing_credentials(): void
    {
        $admin = User::factory()->create()->assignRole('Administrador');
        Livewire::actingAs($admin)->test(Workspace::class, ['section' => 'integrations'])
            ->set('hikcentralUserId', "invalid\nheader")->call('saveHikcentral')->assertHasErrors('hikcentralUserId')
            ->set('hikcentralUserId', ' api-user ')->call('saveHikcentral')->assertHasNoErrors()
            ->assertSet('hikcentralUserId', 'api-user');
        $this->assertSame('api-user', Settings::hikcentral()['user_id']);
        $this->assertSame('key', Settings::hikcentral()['key']);
        $this->assertSame('secret', Settings::hikcentral()['secret']);
    }

    public function test_vehicle_export_requires_an_available_rfid_and_does_not_reserve_on_failure(): void
    {
        $admin = User::factory()->create()->assignRole('Administrador');
        $component = $this->vehicleForm($admin);
        $component->set('vehicleRfidId', '')->call('saveVehicle')->assertHasErrors('vehicleRfidId');
        $removed = RfidTag::create(['number' => '009999', 'removed_at' => now()]);
        $reserved = RfidTag::create(['number' => '008888']);
        Vehicle::create(['plate' => 'RESERVED', 'ownership' => 'company', 'description' => 'Reserved vehicle', 'hikcentral_rfid_tag_id' => $reserved->id]);
        $assigned = RfidTag::create(['number' => '007777']);
        RfidAssignment::create(['rfid_tag_id' => $assigned->id, 'active_tag_id' => $assigned->id, 'assigned_by' => $admin->id, 'assigned_at' => now()]);
        $person = Person::create(['employee_number' => 'P-1', 'name' => 'Persona']);
        $pending = app(RfidService::class)->assign('006666', $person->id, null, [], $admin);
        app(RfidService::class)->revoke($pending->id);
        $device = Device::create(['name' => 'Puerta', 'model' => 'Test']);
        Provisioning::create(['rfid_assignment_id' => $pending->id, 'device_id' => $device->id, 'operation' => 'delete', 'status' => 'pending']);
        $component->assertViewHas('vehicleRfidTags', fn ($tags) => $tags->pluck('id')->all() === [RfidTag::where('number', '000123')->sole()->id]);
        foreach ([$removed, $reserved, $assigned, $pending->tag] as $tag) {
            $component->set('vehicleRfidId', (string) $tag->id)->call('saveVehicle')->assertHasErrors('vehicleRfidId');
        }
        Http::assertNothingSent();
        $this->assertDatabaseCount('vehicles', 1);
        $this->assertNull(RfidTag::where('number', '000123')->sole()->hikcentralVehicle);
    }

    public function test_vehicle_rfid_selector_shows_and_updates_the_linked_hikcentral_record_name(): void
    {
        $admin = User::factory()->create()->assignRole('Administrador');
        $group = Group::create(['name' => 'Vehículos', 'source' => 'hikcentral', 'hikcentral_index_code' => '77']);
        Settings::put([ApplyGroupStatus::HIKCENTRAL_VEHICLE_SETTING => '77']);
        Person::create(['employee_number' => 'V-1', 'name' => 'Nombre local', 'hikcentral_id' => 'veh-1', 'group_id' => $group->id, 'active' => false]);
        $existing = RfidTag::create(['number' => '000123']);
        $manual = RfidTag::create(['number' => '000999']);
        $row = ['personId' => 'veh-1', 'personCode' => 'V-1', 'orgIndexCode' => '77'];
        Http::fake([
            self::BASE.'/person/personList' => Http::sequence()
                ->pushResponse($this->listing([array_merge($row, ['personName' => 'Unidad anterior'])]))
                ->pushResponse($this->listing([array_merge($row, ['personName' => 'Unidad <nueva>'])]))
                ->pushResponse($this->listing([$row])),
            self::BASE.'/person/personCode/personInfo' => Http::response(['code' => '0', 'data' => [
                'personCode' => 'V-1', 'personId' => 'veh-1', 'cards' => [['cardNo' => '000123'], ['cardNo' => '000124']],
            ]]),
        ]);

        $sync = app(SyncHikCentralDirectory::class);
        $sync->cards($admin);
        $this->assertSame('Unidad anterior', $existing->fresh()->hikcentral_name);
        $this->assertSame('Unidad anterior', RfidTag::where('number', '000124')->sole()->hikcentral_name);
        $sync->cards($admin);
        $sync->cards($admin);

        Livewire::actingAs($admin)->test(Workspace::class, ['section' => 'vehicles'])
            ->call('createVehicle')
            ->assertSeeHtml('<option value="'.$existing->id.'">000123 · Unidad &lt;nueva&gt;</option>')
            ->assertSeeHtml('<option value="'.$manual->id.'">000999</option>')
            ->assertDontSee('Unidad anterior');
        $this->assertSame('Unidad <nueva>', RfidTag::where('number', '000124')->sole()->hikcentral_name);
    }

    public function test_vehicle_export_cannot_select_an_rfid_from_another_company(): void
    {
        $admin = User::factory()->create()->assignRole('Administrador');
        $company = Company::create(['name' => 'Empresa A', 'short_name' => 'A']);
        $other = Company::create(['name' => 'Empresa B', 'short_name' => 'B']);
        $tag = RfidTag::create(['number' => '009999', 'company_id' => $other->id]);
        $this->vehicleForm($admin)->set('vehicleOwnership', 'company')
            ->set('vehicleCompanyId', (string) $company->id)->set('vehicleRfidId', (string) $tag->id)
            ->call('saveVehicle')->assertHasErrors('vehicleRfidId');
        $operator = User::factory()->create()->givePermissionTo('vehicles.create');
        $this->vehicleForm($operator)->set('vehicleRfidId', (string) $tag->id)
            ->call('saveVehicle')->assertHasErrors('vehicleRfidId')
            ->assertViewHas('vehicleRfidTags', fn ($tags) => $tags->isEmpty());
        Http::assertNothingSent();
        $this->assertDatabaseCount('vehicles', 0);
    }

    public function test_vehicle_export_retry_rejects_a_remote_person_with_a_different_rfid(): void
    {
        $admin = User::factory()->create()->assignRole('Administrador');
        $this->configureVehicleExport();
        Http::fake([
            self::BASE.'/person/personList' => $this->listing([[
                'personId' => 'already-created', 'personCode' => 'ABC-123', 'personGivenName' => 'ABC-123',
                'personFamilyName' => 'Hilux', 'orgIndexCode' => '77',
            ]]),
            self::BASE.'/person/personCode/personInfo' => Http::response(['code' => '0', 'data' => [
                'personId' => 'already-created', 'personCode' => 'ABC-123', 'cards' => [['cardNo' => '123']],
            ]]),
        ]);
        $this->vehicleForm($admin)->call('saveVehicle')->assertHasErrors('hikcentral');
        $this->assertDatabaseCount('vehicles', 0);
        $this->assertNull(RfidTag::sole()->hikcentralVehicle);
        Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/person/single/add'));
    }

    private function configureVehicleExport(): void
    {
        $this->freezeTime();
        Group::create(['name' => 'Vehículos', 'source' => 'hikcentral', 'hikcentral_index_code' => '77']);
        Settings::put([ApplyGroupStatus::HIKCENTRAL_VEHICLE_SETTING => '77']);
        config(['hikvision.hikcentral.user_id' => 'api-user']);
    }

    private function vehicleForm(User $admin, string $plate = 'ABC-123'): Testable
    {
        $tag = RfidTag::create(['number' => str_pad((string) (123 + RfidTag::count()), 6, '0', STR_PAD_LEFT)]);

        return Livewire::actingAs($admin)->test(Workspace::class, ['section' => 'vehicles'])
            ->call('createVehicle')->set('plate', $plate)->set('vehicleBrand', 'Toyota')->set('vehicleModel', 'Hilux')
            ->set('vehicleVersion', 'SR')->set('vehicleColor', 'Blanco')->set('vehicleOwnership', 'personal')
            ->set('vehicleRfidId', (string) $tag->id);
    }

    private function runJob(bool $manual = false): void
    {
        app()->call([new SyncHikCentral($manual), 'handle']);
    }
}
