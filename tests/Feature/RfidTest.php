<?php

namespace Tests\Feature;

use App\Jobs\ProvisionRfid;
use App\Livewire\RecentEventsTable;
use App\Livewire\Workspace;
use App\Models\Company;
use App\Models\Device;
use App\Models\DeviceReader;
use App\Models\Movement;
use App\Models\Person;
use App\Models\Provisioning;
use App\Models\RfidTag;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\IsapiClient;
use App\Services\RecordMovement;
use App\Services\RfidService;
use App\Support\Settings;
use Carbon\CarbonImmutable;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class RfidTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    private Person $person;

    private Device $device;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        Queue::fake();
        Http::preventStrayRequests();
        $this->actor = User::factory()->create()->assignRole('Administrador');
        $this->actingAs($this->actor);
        $this->person = Person::create(['employee_number' => '001', 'name' => 'Persona Uno']);
        $this->device = Device::create([
            'name' => 'Entrada', 'model' => 'DS-K1T341CMFW', 'base_url' => 'https://192.0.2.10',
            'username' => 'admin', 'password' => 'secret', 'location' => 'Puerta norte',
            'direction' => 'entry', 'read_enabled' => true, 'write_enabled' => true,
        ]);
    }

    public function test_tag_is_unique_and_preserves_leading_zeroes(): void
    {
        $assignment = app(RfidService::class)->assign('000123', $this->person->id, null, [], $this->actor);
        $this->assertSame('000123', $assignment->tag->number);
        $this->expectException(ValidationException::class);
        app(RfidService::class)->assign('000123', $this->person->id, null, [], $this->actor);
    }

    public function test_rfid_sent_to_hikcentral_can_only_be_assigned_to_its_reserved_vehicle(): void
    {
        $tag = RfidTag::create(['number' => '000123']);
        $vehicle = Vehicle::create(['plate' => 'RESERVED', 'ownership' => 'personal', 'description' => 'Reserved vehicle', 'hikcentral_rfid_tag_id' => $tag->id]);
        $other = Vehicle::create(['plate' => 'OTHER', 'ownership' => 'personal', 'description' => 'Other vehicle']);
        $service = app(RfidService::class);
        foreach ([null, $other->id] as $vehicleId) {
            try {
                $service->assign($tag->number, $this->person->id, $vehicleId, [], $this->actor);
                $this->fail('A reserved RFID must not be assigned to another holder.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('number', $exception->errors());
            }
        }
        $assignment = $service->assign($tag->number, $this->person->id, $vehicle->id, [], $this->actor);
        $this->assertSame($vehicle->id, $assignment->vehicle_id);
        $this->assertSame('000123', $assignment->tag->number);
    }

    public function test_vehicle_lists_show_current_local_and_hikcentral_rfid_numbers(): void
    {
        $service = app(RfidService::class);
        $local = Vehicle::create(['plate' => 'LOCAL', 'ownership' => 'company', 'description' => 'Local']);
        $assignment = $service->assign('000100', null, $local->id, [], $this->actor);
        $secondAssignment = $service->assign('100', null, $local->id, [], $this->actor);
        $reservedTag = RfidTag::create(['number' => '200']);
        $hik = Vehicle::create(['plate' => 'HIK', 'ownership' => 'company', 'description' => 'HikCentral', 'hikcentral_rfid_tag_id' => $reservedTag->id]);
        $service->assign('200', null, $hik->id, [], $this->actor);
        $reservedOnlyTag = RfidTag::create(['number' => '00201']);
        Vehicle::create(['plate' => 'RESERVED-ONLY', 'description' => 'HikCentral', 'hikcentral_rfid_tag_id' => $reservedOnlyTag->id]);
        $removedTag = RfidTag::create(['number' => '300', 'removed_at' => now()]);
        Vehicle::create(['plate' => 'REMOVED', 'description' => 'Retirada', 'hikcentral_rfid_tag_id' => $removedTag->id]);
        Vehicle::create(['plate' => 'EMPTY', 'description' => 'Sin RFID']);
        $inactive = Vehicle::create(['plate' => 'INACTIVE', 'ownership' => 'company', 'description' => 'Inactivo']);
        $service->assign('400', null, $inactive->id, [], $this->actor);
        $inactive->update(['active' => false]);

        $component = Livewire::test(Workspace::class, ['section' => 'vehicles'])
            ->assertSee('RFID asignado')
            ->set('search', 'LOCAL')->assertSeeHtml('<td>000100, 100</td>')
            ->set('search', 'HIK')->assertSeeHtml('<td>200</td>')
            ->set('search', 'RESERVED-ONLY')->assertSeeHtml('<td>00201</td>')
            ->set('search', 'REMOVED')->assertSeeHtml('<td>—</td><td></td><td><div class="actions">')
            ->set('search', 'EMPTY')->assertSeeHtml('<td>—</td><td></td><td><div class="actions">');

        $service->revoke($assignment->id);
        $component->set('search', 'LOCAL')->assertSeeHtml('<td>100</td>')->assertDontSee('000100');
        $service->revoke($secondAssignment->id);
        $component->call('$refresh')->assertSeeHtml('<td>—</td><td></td><td><div class="actions">');

        Livewire::test(Workspace::class, ['section' => 'inactive-vehicles'])
            ->assertSee('RFID asignado')->assertSeeHtml('<td>400</td>');
    }

    public function test_deleting_a_vehicle_revokes_all_cards_and_preserves_history(): void
    {
        $service = app(RfidService::class);
        $tag = RfidTag::create(['number' => '0100']);
        $vehicle = Vehicle::create(['plate' => 'DELETE-1', 'description' => 'Personal', 'ownership' => 'personal', 'hikcentral_rfid_tag_id' => $tag->id]);
        $assignment = $service->assign('0100', $this->person->id, $vehicle->id, [$this->device->id], $this->actor);
        $second = $service->assign('0200', $this->person->id, $vehicle->id, [], $this->actor);
        $movement = app(RecordMovement::class)->record($this->device, ['serialNo' => 1, 'time' => now()->addSecond()->toIso8601String(), 'major' => 5, 'minor' => 1, 'cardNo' => '0100']);

        Livewire::test(Workspace::class, ['section' => 'vehicles'])
            ->assertSeeHtml('wire:click="deleteVehicle('.$vehicle->id.')"')
            ->call('deleteVehicle', $vehicle->id)->assertHasNoErrors()->assertDontSee('DELETE-1');

        $this->assertSoftDeleted('vehicles', ['id' => $vehicle->id, 'hikcentral_rfid_tag_id' => null]);
        foreach ([$assignment, $second] as $item) {
            $this->assertNotNull($item->fresh()->revoked_at);
            $this->assertNull($item->fresh()->active_tag_id);
            $this->assertSame('DELETE-1', $item->fresh()->vehicle->plate);
        }
        $this->assertSame('DELETE-1', $movement->fresh()->vehicle->plate);
        $this->assertDatabaseHas('provisionings', ['rfid_assignment_id' => $assignment->id, 'operation' => 'delete', 'status' => 'pending']);
        $this->assertDatabaseHas('activity_log', ['subject_type' => Vehicle::class, 'subject_id' => $vehicle->id, 'description' => 'deleted']);
        $this->assertNull($tag->fresh()->hikcentralVehicle);
        $this->assertDatabaseHas('people', ['id' => $this->person->id]);
        Livewire::test(Workspace::class, ['section' => 'inactive-vehicles'])->assertDontSee('DELETE-1');
        Livewire::test(Workspace::class, ['section' => 'rfid'])->assertSee('DELETE-1');
        Livewire::test(RecentEventsTable::class, ['showVehicles' => true])->assertSee('DELETE-1');
    }

    public function test_deleting_inactive_vehicle_releases_a_reserved_tag_without_an_assignment(): void
    {
        $tag = RfidTag::create(['number' => '0300']);
        $vehicle = Vehicle::create(['plate' => 'INACTIVE', 'description' => 'Inactivo', 'active' => false, 'hikcentral_rfid_tag_id' => $tag->id]);

        Livewire::test(Workspace::class, ['section' => 'inactive-vehicles'])
            ->call('deleteVehicle', $vehicle->id)->assertHasNoErrors()->assertDontSee('INACTIVE');
        $this->assertSoftDeleted('vehicles', ['id' => $vehicle->id, 'hikcentral_rfid_tag_id' => null]);
        $this->assertNull($tag->fresh()->hikcentralVehicle);
        $replacement = Vehicle::create(['plate' => 'NEW', 'description' => 'Reemplazo', 'ownership' => 'company']);
        $assignment = app(RfidService::class)->assign('0300', null, $replacement->id, [], $this->actor);
        $this->assertSame($replacement->id, $assignment->vehicle_id);
    }

    public function test_deleting_a_vehicle_requires_access_to_the_vehicle_and_all_its_assignments(): void
    {
        $alpha = Company::create(['name' => 'Alfa', 'short_name' => 'AL']);
        $beta = Company::create(['name' => 'Beta', 'short_name' => 'BE']);
        DB::table('company_role')->insert(['company_id' => $alpha->id, 'role_id' => Role::findByName('Operador', 'web')->id]);
        $personAlpha = Person::create(['employee_number' => 'A', 'name' => 'Alfa', 'company_id' => $alpha->id]);
        $personBeta = Person::create(['employee_number' => 'B', 'name' => 'Beta', 'company_id' => $beta->id]);
        $vehicle = Vehicle::create(['plate' => 'SHARED', 'ownership' => 'personal', 'description' => 'Compartido']);
        $first = app(RfidService::class)->assign('100', $personAlpha->id, $vehicle->id, [], $this->actor);
        $second = app(RfidService::class)->assign('200', $personBeta->id, $vehicle->id, [], $this->actor);
        $other = Vehicle::create(['plate' => 'OTHER', 'ownership' => 'company', 'company_id' => $beta->id, 'description' => 'Otra empresa']);
        $allowed = Vehicle::create(['plate' => 'ALLOWED', 'ownership' => 'company', 'company_id' => $alpha->id, 'description' => 'Empresa propia']);
        $operator = User::factory()->create()->assignRole('Operador');

        Livewire::actingAs($operator)->test(Workspace::class, ['section' => 'vehicles'])
            ->call('deleteVehicle', $vehicle->id)->assertHasErrors('vehicle')
            ->call('deleteVehicle', $allowed->id)->assertHasNoErrors()
            ->call('deleteVehicle', $other->id)->assertNotFound();
        $this->assertSoftDeleted('vehicles', ['id' => $allowed->id]);
        $this->assertNull($vehicle->fresh()->deleted_at);
        $this->assertNull($first->fresh()->revoked_at);
        $this->assertNull($second->fresh()->revoked_at);

        $auditor = User::factory()->create()->assignRole('Auditor');
        Livewire::actingAs($auditor)->test(Workspace::class, ['section' => 'vehicle-events'])
            ->call('deleteVehicle', $vehicle->id)->assertForbidden();
    }

    public function test_revocation_blocks_reuse_until_remote_deletion_confirmed(): void
    {
        $service = app(RfidService::class);
        $assignment = $service->assign('123', $this->person->id, null, [$this->device->id], $this->actor);
        $service->revoke($assignment->id);
        $this->assertNotNull($assignment->fresh()->revoked_at);
        $this->assertDatabaseHas('provisionings', ['operation' => 'delete', 'status' => 'pending']);
        Queue::assertPushed(ProvisionRfid::class, 2);
        $this->expectException(ValidationException::class);
        $service->assign('123', $this->person->id, null, [], $this->actor);
    }

    public function test_remote_write_confirms_status_and_cancelled_high_does_not_reactivate_card(): void
    {
        $this->fakeDevice();
        $service = app(RfidService::class);
        $assignment = $service->assign('123', $this->person->id, null, [$this->device->id], $this->actor);
        $upsert = Provisioning::firstOrFail();
        (new ProvisionRfid($upsert->id))->handle(app(IsapiClient::class));
        $this->assertSame('applied', $upsert->fresh()->status);
        Http::assertSentCount(6);
        $service->revoke($assignment->id);
        $delete = Provisioning::where('operation', 'delete')->firstOrFail();
        (new ProvisionRfid($delete->id))->handle(app(IsapiClient::class));
        $this->assertSame('applied', $delete->fresh()->status);
        (new ProvisionRfid($upsert->id))->handle(app(IsapiClient::class));
        Http::assertSentCount(10);
        $service->assign('123', $this->person->id, null, [], $this->actor);
        $this->assertDatabaseCount('rfid_assignments', 2);
    }

    public function test_http_success_with_device_error_is_not_applied(): void
    {
        $this->fakeDevice(writeStatus: 4);
        app(RfidService::class)->assign('123', $this->person->id, null, [$this->device->id], $this->actor);
        $item = Provisioning::firstOrFail();
        try {
            (new ProvisionRfid($item->id))->handle(app(IsapiClient::class));
            $this->fail('La escritura remota debió fallar.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('no confirmó', $exception->getMessage());
        }
        $this->assertSame('failed', $item->fresh()->status);
    }

    public function test_history_matches_event_time_not_current_owner_and_events_are_idempotent(): void
    {
        $service = app(RfidService::class);
        $vehicle = Vehicle::create(['plate' => 'AAA-001', 'description' => 'Vehículo uno', 'ownership' => 'personal']);
        $this->travelTo(now()->startOfSecond());
        $assignment = $service->assign('000123', $this->person->id, $vehicle->id, [], $this->actor);
        $eventTime = now()->addMinute()->toIso8601String();
        $this->travel(2)->minutes();
        $service->revoke($assignment->id);
        $secondPerson = Person::create(['employee_number' => '002', 'name' => 'Persona Dos']);
        $service->assign('000123', $secondPerson->id, null, [], $this->actor);
        $row = ['serialNo' => 15, 'time' => $eventTime, 'major' => 5, 'minor' => 1, 'cardNo' => '000123', 'employeeNoString' => '001'];
        $recorder = app(RecordMovement::class);
        $first = $recorder->record($this->device, $row);
        $second = $recorder->record($this->device, $row);
        $this->assertSame($first->id, $second->id);
        $this->assertSame($this->person->id, $first->person_id);
        $this->assertSame($vehicle->id, $first->vehicle_id);
        $this->assertDatabaseCount('movements', 1);
    }

    public function test_company_vehicles_are_assigned_alone_and_locally_while_personal_vehicles_require_their_person(): void
    {
        $service = app(RfidService::class);
        $company = Vehicle::create(['plate' => 'EMP-001', 'description' => 'Camioneta', 'ownership' => 'company']);
        $personal = Vehicle::create(['plate' => 'PER-001', 'description' => 'Sedán', 'ownership' => 'personal']);
        $legacy = Vehicle::create(['plate' => 'OLD-001', 'description' => 'Sin tipo']);
        $inactive = Vehicle::create(['plate' => 'INA-001', 'description' => 'Baja', 'ownership' => 'company', 'active' => false]);
        $rejected = [
            ['personId', fn () => $service->assign('100', null, null, [], $this->actor)],
            ['personId', fn () => $service->assign('101', null, $personal->id, [], $this->actor)],
            ['personId', fn () => $service->assign('102', $this->person->id, $company->id, [], $this->actor)],
            ['deviceIds', fn () => $service->assign('103', null, $company->id, [$this->device->id], $this->actor)],
            ['vehicleId', fn () => $service->assign('104', $this->person->id, $legacy->id, [], $this->actor)],
            ['vehicleId', fn () => $service->assign('105', null, $inactive->id, [], $this->actor)],
        ];
        foreach ($rejected as [$field, $attempt]) {
            try {
                $attempt();
                $this->fail("Se esperaba rechazo en $field.");
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey($field, $exception->errors());
            }
        }
        $this->assertDatabaseCount('rfid_assignments', 0);

        $alone = $service->assign('200', null, $company->id, [], $this->actor);
        $together = $service->assign('201', $this->person->id, $personal->id, [], $this->actor);
        $this->assertSame([null, $company->id, $this->person->id, $personal->id], [$alone->person_id, $alone->vehicle_id, $together->person_id, $together->vehicle_id]);

        $movement = app(RecordMovement::class)->record($this->device, ['serialNo' => 7, 'time' => now()->addSecond()->toIso8601String(), 'major' => 5, 'minor' => 1, 'cardNo' => '200']);
        $this->assertSame([null, $company->id], [$movement->person_id, $movement->vehicle_id]);
        RfidTag::create(['number' => '300']);
        $unassignedPersonal = Vehicle::create(['plate' => 'PER-002', 'description' => 'Sedán libre', 'ownership' => 'personal']);
        Livewire::test(Workspace::class, ['section' => 'rfid'])->assertSee('EMP-001')
            ->set('number', '300')->set('personId', '')->set('vehicleId', (string) $unassignedPersonal->id)->call('assign')->assertHasErrors('personId');
    }

    public function test_readers_define_direction_and_dashboard_shows_vehicle_tag_and_passage(): void
    {
        $vehicle = Vehicle::create(['plate' => 'XYZ-987', 'description' => 'Pickup', 'brand' => 'Nissan', 'model' => 'NP300', 'color' => 'Blanco', 'ownership' => 'personal']);
        app(RfidService::class)->assign('000123', $this->person->id, $vehicle->id, [], $this->actor);
        $recorder = app(RecordMovement::class);
        $entry = $recorder->record($this->device, ['serialNo' => 1, 'time' => now()->addSecond()->toIso8601String(), 'major' => 5, 'minor' => 1, 'cardNo' => '000123', 'cardReaderNo' => 1]);
        $exit = $recorder->record($this->device, ['serialNo' => 2, 'time' => now()->addSeconds(12)->toIso8601String(), 'major' => 5, 'minor' => 1, 'cardNo' => '000123', 'cardReaderNo' => 2]);
        $this->assertSame(2, $this->device->readers()->count());
        $this->assertSame(['entry', 'entry'], [$entry->direction, $exit->direction]);

        Livewire::test(Workspace::class, ['section' => 'devices'])
            ->assertSee('Lector 2')
            ->call('setReaderDirection', $exit->device_reader_id, 'sideways')->assertHasErrors('readerDirection')
            ->call('setReaderDirection', $exit->device_reader_id, 'exit')->assertHasNoErrors();

        $this->assertSame(['entry', 'exit'], [$entry->fresh()->direction, $exit->fresh()->direction]);
        Livewire::test(Workspace::class, ['section' => 'vehicle-events'])
            ->assertSeeInOrder(['Entradas y salidas con tag', 'Personal', 'Nissan · NP300 · Blanco', 'XYZ-987', 'Persona Uno', '000123', 'Entró', 'Lector 1']);
        Livewire::test(Workspace::class, ['section' => 'people-events'])
            ->assertSee('Entradas y salidas de personas')->assertDontSee('Persona Uno')->assertDontSee('XYZ-987');
        $this->get('/dashboard')->assertRedirect('/vehicle-events');
        $this->assertSame('Entrada denegada', (new Movement(['direction' => 'entry', 'event_type' => '197634']))->passage());
        $this->assertSame('Salió', (new Movement(['direction' => 'exit', 'event_type' => '196893']))->passage());
    }

    public function test_dashboard_poll_updates_only_the_recent_events_table_for_each_panel(): void
    {
        $vehicle = Vehicle::create(['plate' => 'TAG-123', 'description' => 'Pickup', 'ownership' => 'personal']);
        app(RfidService::class)->assign('00987', $this->person->id, $vehicle->id, [], $this->actor);

        $people = Livewire::test(RecentEventsTable::class, ['showVehicles' => false])
            ->assertSee('Aún no hay movimientos de personas.');
        $vehicles = Livewire::test(RecentEventsTable::class, ['showVehicles' => true])
            ->assertSee('Aún no hay movimientos de vehículos.');

        app(RecordMovement::class)->record($this->device, [
            'serialNo' => 1, 'time' => now()->addSecond()->toIso8601String(), 'major' => 5, 'minor' => 1, 'cardNo' => '00987',
        ]);

        $people->call('$refresh')->assertSee('Aún no hay movimientos de personas.')->assertDontSee('00987')->assertDontSee('page-heading');
        $vehicles->call('$refresh')->assertSeeInOrder(['TAG-123', '00987'])->assertDontSee('Procesando solicitud');

        foreach (['people-events', 'vehicle-events'] as $section) {
            $html = $this->get(route($section))->assertOk()->getContent();
            $this->assertMatchesRegularExpression('/<div(?=[^>]*wire:id=")(?=[^>]*class="table-wrap")(?=[^>]*wire:poll\.30s)[^>]*>/', $html);
            $this->assertSame(1, substr_count($html, 'wire:poll.30s'));
        }
    }

    public function test_summary_counts_all_grouped_entries_and_exits_by_type_and_company(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-14 15:00:00', 'UTC'));
        Settings::put(['timezone' => 'America/Mexico_City']);
        $alpha = Company::create(['name' => 'Alfa', 'short_name' => 'AL']);
        $beta = Company::create(['name' => 'Beta', 'short_name' => 'BE']);
        DB::table('company_role')->insert(['company_id' => $alpha->id, 'role_id' => Role::findByName('Operador', 'web')->id]);
        $this->device->update(['company_id' => $alpha->id]);
        $other = Device::create(['name' => 'Otro', 'model' => 'Prueba', 'company_id' => $beta->id]);
        $unassigned = Device::create(['name' => 'Sin empresa', 'model' => 'Prueba']);
        $vehicle = Vehicle::create(['plate' => 'AUTO-1', 'description' => 'Vehículo', 'ownership' => 'company', 'company_id' => $alpha->id]);
        $record = fn (string $id, string $time, array $fields = []) => Movement::create(array_replace([
            'device_id' => $this->device->id, 'external_id' => $id, 'event_type' => '5:1', 'direction' => 'entry',
            'location' => 'Acceso', 'occurred_at' => $time, 'received_at' => now(), 'payload' => [],
            'person_id' => $this->person->id, 'card_number' => $id,
        ], $fields));

        $record('p1', '2026-12-14 07:00:00', ['card_number' => 'P']);
        $record('p2', '2026-12-14 07:00:05', ['card_number' => 'P', 'direction' => 'exit']);
        $record('p3', '2026-12-14 07:01:00', ['direction' => 'exit']);
        $record('p-midnight1', '2026-12-14 05:59:58', ['card_number' => 'PMID']);
        $record('p-midnight2', '2026-12-14 06:00:04', ['card_number' => 'PMID']);
        $record('p-midnight3', '2026-12-14 06:00:20', ['card_number' => 'PMID', 'direction' => 'exit']);
        $record('ambiguous1', '2026-12-14 07:06:00', ['card_number' => 'AMB']);
        $record('ambiguous2', '2026-12-14 07:06:00', ['card_number' => 'AMB', 'direction' => 'exit']);
        $record('denied', '2026-12-14 07:02:00', ['event_type' => '197635']);
        $record('alarm', '2026-12-14 07:03:00', ['event_type' => '198657']);
        $record('unknown', '2026-12-14 07:04:00', ['direction' => 'unknown']);
        $record('unidentified', '2026-12-14 07:05:00', ['person_id' => null]);
        $record('v1', '2026-12-14 08:00:00', ['vehicle_id' => $vehicle->id, 'card_number' => 'V']);
        $record('v2', '2026-12-14 08:01:40', ['vehicle_id' => $vehicle->id, 'card_number' => 'V', 'direction' => 'exit']);
        $record('v3', '2026-12-14 08:03:01', ['vehicle_id' => $vehicle->id, 'card_number' => 'V', 'direction' => 'exit']);
        $entryReader = DeviceReader::create(['device_id' => $this->device->id, 'external_id' => '1']);
        $exitReader = DeviceReader::create(['device_id' => $this->device->id, 'external_id' => '2', 'paired_reader_id' => $entryReader->id]);
        $entryReader->update(['paired_reader_id' => $exitReader->id]);
        $record('pair1', '2026-12-14 08:10:00', ['vehicle_id' => $vehicle->id, 'card_number' => 'PAIR', 'device_reader_id' => $entryReader->id]);
        $record('pair2', '2026-12-14 08:10:05', ['vehicle_id' => $vehicle->id, 'card_number' => 'PAIR', 'device_reader_id' => $exitReader->id, 'direction' => 'exit']);
        $record('pair-unknown1', '2026-12-14 08:15:00', ['vehicle_id' => $vehicle->id, 'card_number' => 'PAIR-UNKNOWN', 'device_reader_id' => $entryReader->id, 'direction' => 'unknown']);
        $record('pair-unknown2', '2026-12-14 08:15:05', ['vehicle_id' => $vehicle->id, 'card_number' => 'PAIR-UNKNOWN', 'device_reader_id' => $exitReader->id]);
        $record('midnight1', '2026-12-14 05:57:00', ['vehicle_id' => $vehicle->id, 'card_number' => 'MID']);
        $record('midnight2', '2026-12-14 05:59:50', ['vehicle_id' => $vehicle->id, 'card_number' => 'MID']);
        $record('midnight3', '2026-12-14 06:00:10', ['vehicle_id' => $vehicle->id, 'card_number' => 'MID']);
        $record('beta', '2026-12-14 09:00:00', ['device_id' => $other->id]);
        $record('no-company', '2026-12-14 09:01:00', ['device_id' => $unassigned->id, 'vehicle_id' => $vehicle->id, 'direction' => 'exit']);
        $record('tomorrow', '2026-12-15 06:00:00', []);
        foreach (range(1, 25) as $index) {
            $record('extra-'.$index, '2026-12-14 10:00:00');
        }

        $alphaCounts = ['people' => ['entry' => 26, 'exit' => 2], 'vehicles' => ['entry' => 3, 'exit' => 1]];
        $total = ['people' => ['entry' => 27, 'exit' => 2], 'vehicles' => ['entry' => 3, 'exit' => 2]];
        Livewire::actingAs($this->actor)->test(Workspace::class, ['section' => 'summary'])
            ->assertViewHas('summary', fn (array $summary) => $summary['date'] === '2026-12-14'
                && $summary['events_today'] === $total
                && array_column($summary['companies'], 'events', 'name')['Alfa'] === $alphaCounts)
            ->assertSee('Entradas de personas hoy')->assertSee('Salidas de vehículos hoy');
        $operator = User::factory()->create()->assignRole('Operador');
        Livewire::actingAs($operator)->test(Workspace::class, ['section' => 'summary'])
            ->assertViewHas('summary', fn (array $summary) => $summary['events_today'] === $alphaCounts
                && array_column($summary['companies'], 'name') === ['Alfa']);
        Settings::flush();
    }

    public function test_vehicle_events_show_current_related_people_and_leave_the_line_blank_when_none_exist(): void
    {
        $vehicle = Vehicle::create(['plate' => 'ABC-123', 'description' => 'Camioneta', 'ownership' => 'personal']);
        $service = app(RfidService::class);
        $service->assignHikCentralVehicleTag('0100', $vehicle, $this->actor);
        $movement = app(RecordMovement::class)->record($this->device, [
            'serialNo' => 1, 'time' => now()->addSecond()->toIso8601String(), 'major' => 5, 'minor' => 1, 'cardNo' => '0100',
        ]);
        $this->assertNull($movement->person_id);
        $first = $service->assign('0200', $this->person->id, $vehicle->id, [], $this->actor);
        $duplicate = $service->assign('0300', $this->person->id, $vehicle->id, [], $this->actor);
        $secondPerson = Person::create(['employee_number' => '002', 'name' => 'Persona Dos']);
        $second = $service->assign('0400', $secondPerson->id, $vehicle->id, [], $this->actor);

        $component = Livewire::test(RecentEventsTable::class, ['showVehicles' => true])
            ->assertSeeInOrder(['Personal', 'Camioneta', 'ABC-123', 'Persona Uno, Persona Dos', '0100'])
            ->assertSeeHtml('<br><small>Persona: Persona Uno, Persona Dos</small>');
        foreach ([$first, $duplicate, $second] as $assignment) {
            $service->revoke($assignment->id);
        }
        $component->call('$refresh')->assertDontSee('Persona Uno')->assertDontSee('Persona Dos')
            ->assertSeeInOrder(['Personal', 'Camioneta', 'ABC-123', '0100'])
            ->assertSeeHtml('<br><small></small>');
    }

    public function test_vehicle_events_show_company_number_and_unclassified_vehicles(): void
    {
        $company = Company::create(['name' => 'Empresa', 'short_name' => 'EM']);
        $vehicles = [
            Vehicle::create(['plate' => 'EMP-001', 'description' => 'Camión', 'ownership' => 'company', 'company_id' => $company->id, 'economic_number' => '0000']),
            Vehicle::create(['plate' => 'EMP-002', 'description' => 'Camioneta', 'ownership' => 'company', 'company_id' => $company->id]),
            Vehicle::create(['plate' => 'SIN-TIPO', 'description' => 'Importado']),
        ];
        foreach ($vehicles as $index => $vehicle) {
            $tag = (string) (9100 + $index);
            app(RfidService::class)->assignHikCentralVehicleTag($tag, $vehicle, $this->actor);
            app(RecordMovement::class)->record($this->device, [
                'serialNo' => $index + 1, 'time' => now()->addSeconds($index + 1)->toIso8601String(),
                'major' => 5, 'minor' => 1, 'cardNo' => $tag,
            ]);
        }

        Livewire::test(RecentEventsTable::class, ['showVehicles' => true])
            ->assertSeeHtml('<strong>De la empresa</strong><br><small>Camión</small><br><small>Placa: EMP-001</small><br><small>Número económico: 0000</small>')
            ->assertSeeHtml('<strong>De la empresa</strong><br><small>Camioneta</small><br><small>Placa: EMP-002</small><br><small></small>')
            ->assertSeeHtml('<strong>Sin clasificar</strong><br><small>Importado</small><br><small>Placa: SIN-TIPO</small><br><small></small>');
    }

    public function test_vehicle_event_related_people_respect_company_access(): void
    {
        $alpha = Company::create(['name' => 'Alfa', 'short_name' => 'AL']);
        $beta = Company::create(['name' => 'Beta', 'short_name' => 'BE']);
        DB::table('company_role')->insert(['company_id' => $alpha->id, 'role_id' => Role::findByName('Operador', 'web')->id]);
        $this->device->update(['company_id' => $alpha->id]);
        $alphaPerson = Person::create(['employee_number' => 'A', 'name' => 'Responsable Alfa', 'company_id' => $alpha->id]);
        $betaPerson = Person::create(['employee_number' => 'B', 'name' => 'Responsable Beta', 'company_id' => $beta->id]);
        $vehicle = Vehicle::create(['plate' => 'SHARED-1', 'description' => 'Compartido', 'ownership' => 'personal']);
        $service = app(RfidService::class);
        $service->assign('100', $alphaPerson->id, $vehicle->id, [], $this->actor);
        $service->assign('200', $betaPerson->id, $vehicle->id, [], $this->actor);
        app(RecordMovement::class)->record($this->device, [
            'serialNo' => 1, 'time' => now()->addSecond()->toIso8601String(), 'major' => 5, 'minor' => 1, 'cardNo' => '100',
        ]);

        $operator = User::factory()->create()->assignRole('Operador');
        Livewire::actingAs($operator)->test(RecentEventsTable::class, ['showVehicles' => true])
            ->assertSeeInOrder(['Personal', 'Compartido', 'SHARED-1', 'Responsable Alfa', '100'])
            ->assertDontSee('Responsable Beta');
    }

    public function test_vehicle_readings_within_180_seconds_are_one_passage(): void
    {
        $tag = '00042';
        $vehicle = Vehicle::create(['plate' => 'AUTO-42', 'description' => 'Pickup', 'ownership' => 'personal']);
        app(RfidService::class)->assign($tag, $this->person->id, $vehicle->id, [], $this->actor);
        $time = now()->startOfSecond();
        $record = fn (int $id, int $seconds) => app(RecordMovement::class)->record($this->device, [
            'serialNo' => $id,
            'time' => $time->copy()->addSeconds($seconds)->toIso8601String(),
            'major' => 5,
            'minor' => 1,
            'cardNo' => $tag,
        ]);
        $first = $record(1, 0);
        $withinWindow = $record(2, 180);
        $nextPassage = $record(3, 181);

        Livewire::test(RecentEventsTable::class, ['showVehicles' => true])
            ->assertSeeHtml('wire:key="recent-event-'.$first->id.'"')
            ->assertDontSeeHtml('wire:key="recent-event-'.$withinWindow->id.'"')
            ->assertSeeHtml('wire:key="recent-event-'.$nextPassage->id.'"')
            ->call('showReadings', $first->id)
            ->assertSeeHtml('wire:key="tag-reading-'.$first->id.'"')
            ->assertSeeHtml('wire:key="tag-reading-'.$withinWindow->id.'"')
            ->assertDontSeeHtml('wire:key="tag-reading-'.$nextPassage->id.'"');
    }

    public function test_paired_readers_combine_opposite_vehicle_reads_for_180_seconds_from_the_first(): void
    {
        $vehicle = Vehicle::create(['plate' => 'PAIR-1', 'description' => 'Camioneta', 'ownership' => 'personal']);
        $service = app(RfidService::class);
        $service->assign('100', $this->person->id, $vehicle->id, [], $this->actor);
        $service->assign('200', $this->person->id, $vehicle->id, [], $this->actor);
        $time = now()->startOfSecond();
        $record = fn (int $id, int $seconds, int $reader, string $card = '100') => app(RecordMovement::class)->record($this->device, [
            'serialNo' => $id, 'time' => $time->copy()->addSeconds($seconds)->toIso8601String(),
            'major' => 5, 'minor' => 1, 'cardNo' => $card, 'cardReaderNo' => $reader,
        ]);
        $first = $record(1, 0, 1);
        $opposite = $record(2, 9, 2);
        $boundary = $record(3, 180, 2);
        $next = $record(4, 181, 1);
        $otherDoor = $record(5, 10, 3);
        $otherTag = $record(6, 11, 2, '200');
        $laterEntry = $record(7, 400, 2);
        $laterExit = $record(8, 409, 1);
        $first->reader->update(['door_index_code' => 'door-exit', 'direction' => 'exit']);
        $opposite->reader->update(['door_index_code' => 'door-entry', 'direction' => 'entry']);
        $otherDoor->reader->update(['door_index_code' => 'other-door']);
        $first->update(['direction' => 'exit']);
        $next->update(['direction' => 'exit']);
        $laterExit->update(['direction' => 'exit']);

        $panel = Livewire::test(RecentEventsTable::class, ['showVehicles' => true])
            ->assertSeeHtml('wire:key="recent-event-'.$first->id.'"')
            ->assertSeeHtml('wire:key="recent-event-'.$opposite->id.'"');
        Livewire::test(Workspace::class, ['section' => 'devices'])
            ->assertSee('Pareja de carril')
            ->call('setReaderPair', $first->reader->id, (string) $opposite->reader->id)->assertHasNoErrors();
        $this->assertSame($opposite->reader->id, $first->reader->fresh()->paired_reader_id);
        $this->assertSame($first->reader->id, $opposite->reader->fresh()->paired_reader_id);

        $panel->call('$refresh')
            ->assertViewHas('recentPassages', function (array $passages) use ($first, $opposite, $boundary, $next, $otherDoor, $otherTag, $laterEntry, $laterExit): bool {
                $byId = collect($passages)->keyBy(fn ($passage) => $passage['movement']->id);

                return $byId->count() === 5 && $byId->get($first->id)['label'] === 'Salió'
                    && ! $byId->has($opposite->id) && ! $byId->has($boundary->id)
                    && $byId->has($next->id) && $byId->has($otherDoor->id) && $byId->has($otherTag->id)
                    && $byId->get($laterEntry->id)['label'] === 'Entró' && ! $byId->has($laterExit->id);
            })
            ->call('showReadings', $first->id)
            ->assertSeeHtml('wire:key="tag-reading-'.$first->id.'"')
            ->assertSeeHtml('wire:key="tag-reading-'.$opposite->id.'"')
            ->assertSeeHtml('wire:key="tag-reading-'.$boundary->id.'"')
            ->assertDontSeeHtml('wire:key="tag-reading-'.$next->id.'"')
            ->assertDontSeeHtml('wire:key="tag-reading-'.$otherDoor->id.'"')
            ->assertDontSeeHtml('wire:key="tag-reading-'.$otherTag->id.'"');
        $this->assertDatabaseCount('movements', 8);
    }

    public function test_paired_readers_do_not_replace_an_unknown_first_direction_with_the_second(): void
    {
        $vehicle = Vehicle::create(['plate' => 'PAIR-2', 'description' => 'Automóvil', 'ownership' => 'personal']);
        app(RfidService::class)->assign('123', $this->person->id, $vehicle->id, [], $this->actor);
        $time = now()->startOfSecond();
        $first = app(RecordMovement::class)->record($this->device, [
            'serialNo' => 1, 'time' => $time->toIso8601String(), 'major' => 5, 'minor' => 1, 'cardNo' => '123', 'cardReaderNo' => 1,
        ]);
        $second = app(RecordMovement::class)->record($this->device, [
            'serialNo' => 2, 'time' => $time->addSeconds(9)->toIso8601String(), 'major' => 5, 'minor' => 1, 'cardNo' => '123', 'cardReaderNo' => 2,
        ]);
        $first->update(['direction' => 'unknown']);
        $second->update(['direction' => 'exit']);
        Livewire::test(Workspace::class, ['section' => 'devices'])
            ->call('setReaderPair', $first->reader->id, (string) $second->reader->id)->assertHasNoErrors();
        $panel = Livewire::test(RecentEventsTable::class, ['showVehicles' => true])
            ->assertSeeHtml('wire:key="recent-event-'.$first->id.'"')
            ->assertDontSeeHtml('wire:key="recent-event-'.$second->id.'"')
            ->assertSee('Sentido no determinado')->assertDontSee('Salió');
        $first->update(['direction' => 'exit', 'event_type' => '197635']);
        $panel->call('$refresh')->assertSee('Salida denegada')->assertDontSee('Salió');
    }

    public function test_reader_pairs_are_reciprocal_scoped_and_can_be_changed(): void
    {
        $alpha = Company::create(['name' => 'Alfa', 'short_name' => 'AL']);
        $beta = Company::create(['name' => 'Beta', 'short_name' => 'BE']);
        DB::table('company_role')->insert(['company_id' => $alpha->id, 'role_id' => Role::findByName('Operador', 'web')->id]);
        $this->device->update(['company_id' => $alpha->id]);
        $otherDevice = Device::create(['name' => 'Otro', 'model' => 'Test', 'company_id' => $beta->id]);
        $readers = collect(range(1, 4))->map(fn (int $id) => DeviceReader::create(['device_id' => $this->device->id, 'external_id' => (string) $id]));
        [$first, $second, $third, $fourth] = $readers;
        $other = DeviceReader::create(['device_id' => $otherDevice->id, 'external_id' => '5']);
        $operator = User::factory()->create()->assignRole('Operador')->givePermissionTo('devices.edit');
        $component = Livewire::actingAs($operator)->test(Workspace::class, ['section' => 'devices'])
            ->call('setReaderPair', $first->id, (string) $second->id)->assertHasNoErrors()
            ->call('setReaderPair', $third->id, (string) $fourth->id)->assertHasNoErrors()
            ->call('setReaderPair', $first->id, (string) $third->id)->assertHasErrors('readerPair');
        $this->assertSame($second->id, $first->fresh()->paired_reader_id);
        $component->call('setReaderPair', $first->id, (string) $other->id)->assertHasErrors('readerPair')
            ->call('setReaderPair', $first->id, (string) $first->id)->assertHasErrors('readerPair')
            ->call('setReaderPair', $first->id, '')->assertHasNoErrors();
        $this->assertNull($first->fresh()->paired_reader_id);
        $this->assertNull($second->fresh()->paired_reader_id);
        $component->call('setReaderPair', $second->id, (string) $first->id)->assertHasNoErrors()
            ->call('setReaderPair', $third->id, '')->assertHasNoErrors()
            ->call('setReaderPair', $first->id, (string) $third->id)->assertHasNoErrors();
        $this->assertNull($second->fresh()->paired_reader_id);
        $this->assertSame($third->id, $first->fresh()->paired_reader_id);
        $this->assertSame($first->id, $third->fresh()->paired_reader_id);
        $component
            ->call('setReaderPair', $other->id, (string) $first->id)->assertNotFound();
        $auditor = User::factory()->create()->assignRole('Auditor');
        Livewire::actingAs($auditor)->test(Workspace::class, ['section' => 'vehicle-events'])
            ->call('setReaderPair', $first->id, '')->assertForbidden();
    }

    public function test_close_reads_of_the_same_tag_show_the_first_valid_direction_and_keep_the_full_history(): void
    {
        $tag = '00042';
        $vehicle = Vehicle::create(['plate' => 'AUTO-42', 'description' => 'Pickup', 'ownership' => 'personal']);
        app(RfidService::class)->assign($tag, $this->person->id, $vehicle->id, [], $this->actor);
        $time = now()->startOfSecond();
        $recorder = app(RecordMovement::class);
        $record = fn (int $id, int $seconds, int $reader) => $recorder->record($this->device, [
            'serialNo' => $id, 'time' => $time->copy()->addSeconds($seconds)->toIso8601String(),
            'major' => 5, 'minor' => 1, 'cardNo' => $tag, 'cardReaderNo' => $reader,
        ]);
        // The first event arrives last; its event time, not its database ID, determines the direction.
        $exit = $record(3, 12, 2);
        $exit->reader->update(['direction' => 'exit']);
        $exit->update(['direction' => 'exit']);
        $entry = $record(2, 2, 1);
        $denied = $record(1, 1, 2);
        $denied->update(['event_type' => '197635']);
        $unassigned = $record(4, -86400, 1);
        $separatePassage = $record(5, 302, 1);

        $panel = Livewire::test(RecentEventsTable::class, ['showVehicles' => true])
            ->assertSee('Entró')->assertDontSee('Salió')->assertDontSee('denegada')
            ->assertSeeHtml('wire:key="recent-event-'.$entry->id.'"')
            ->assertDontSeeHtml('wire:key="recent-event-'.$exit->id.'"')
            ->assertSee('Ver lecturas')
            ->call('showReadings', $entry->id)
            ->assertSee('Lecturas de este paso · tag '.$tag)
            ->assertSee('Tarjeta sin permisos')
            ->assertSeeHtml('wire:key="tag-reading-'.$entry->id.'"')
            ->assertSeeHtml('wire:key="tag-reading-'.$exit->id.'"')
            ->assertSeeHtml('wire:key="tag-reading-'.$denied->id.'"')
            ->assertDontSeeHtml('wire:key="tag-reading-'.$separatePassage->id.'"')
            ->assertDontSeeHtml('wire:key="tag-reading-'.$unassigned->id.'"');

        $panel->call('closeReadings')->assertDontSee('Lecturas de este paso · tag '.$tag);
        Livewire::test(RecentEventsTable::class, ['showVehicles' => false])
            ->assertDontSeeHtml('wire:key="recent-event-'.$entry->id.'"')
            ->call('showReadings', $entry->id)->assertStatus(404);
        $this->assertDatabaseCount('movements', 5);
    }

    public function test_people_events_keep_person_only_movements(): void
    {
        app(RfidService::class)->assign('PERSON-ONLY', $this->person->id, null, [], $this->actor);
        $movement = app(RecordMovement::class)->record($this->device, [
            'serialNo' => 1, 'time' => now()->addSecond()->toIso8601String(), 'major' => 5, 'minor' => 1, 'cardNo' => 'PERSON-ONLY',
        ]);

        Livewire::test(RecentEventsTable::class, ['showVehicles' => false])
            ->assertSee('Persona Uno')->assertSee('PERSON-ONLY')
            ->assertSeeHtml('wire:key="recent-event-'.$movement->id.'"');
    }

    public function test_simultaneous_opposite_reads_do_not_invent_a_direction_or_merge_other_doors(): void
    {
        app(RfidService::class)->assign('77', $this->person->id, null, [], $this->actor);
        $time = now()->addSecond()->toIso8601String();
        $recorder = app(RecordMovement::class);
        $record = fn (int $id) => $recorder->record($this->device, [
            'serialNo' => $id, 'time' => $time, 'major' => 5, 'minor' => 1, 'cardNo' => '77', 'cardReaderNo' => $id,
        ]);
        $entry = $record(1);
        $entry->reader->update(['door_index_code' => 'porton-1']);
        $exit = $record(2);
        $exit->reader->update(['door_index_code' => 'porton-1', 'direction' => 'exit']);
        $exit->update(['direction' => 'exit']);
        $otherDoor = $record(3);
        $otherDoor->reader->update(['door_index_code' => 'porton-2']);

        Livewire::test(RecentEventsTable::class, ['showVehicles' => false])
            ->assertSee('Sentido no determinado')->assertDontSee('Salió')->assertSee('Entró')
            ->assertSeeHtml('wire:key="recent-event-'.$otherDoor->id.'"')
            ->assertDontSeeHtml('wire:key="recent-event-'.$exit->id.'"');
    }

    public function test_long_read_burst_keeps_its_first_event_and_history_only_shows_that_burst(): void
    {
        app(RfidService::class)->assign('00900', $this->person->id, null, [], $this->actor);
        $recorder = app(RecordMovement::class);
        $entry = $recorder->record($this->device, [
            'serialNo' => 1, 'time' => now()->addSecond()->toIso8601String(), 'major' => 5, 'minor' => 1, 'cardNo' => '00900',
        ]);
        $reading = $entry->getAttributes();
        unset($reading['id']);
        $reading['occurred_at'] = $entry->occurred_at->addSeconds(3)->toDateTimeString();
        $reading['direction'] = 'exit';
        Movement::query()->insert(array_map(fn (int $index) => array_replace($reading, ['external_id' => 'duplicate-'.$index]), range(1, 100)));
        $lastReadingId = Movement::where('external_id', 'duplicate-100')->value('id');

        Livewire::test(RecentEventsTable::class, ['showVehicles' => false])
            ->assertSee('Entró')->assertDontSee('Salió')
            ->call('showReadings', $entry->id)
            ->assertSeeHtml('wire:key="tag-reading-'.$entry->id.'"')
            ->assertSeeHtml('wire:key="tag-reading-'.$lastReadingId.'"');
    }

    public function test_unknown_card_does_not_fall_back_to_current_employee(): void
    {
        $movement = app(RecordMovement::class)->record($this->device, [
            'serialNo' => 1, 'time' => now()->toIso8601String(), 'major' => 5, 'minor' => 1,
            'cardNo' => 'unknown', 'employeeNoString' => $this->person->employee_number,
        ]);
        $this->assertNull($movement->person_id);
    }

    public function test_card_is_not_sent_when_employee_is_missing_from_device(): void
    {
        Http::fake(fn ($request) => $request->hasHeader('Authorization')
            ? Http::response(str_contains($request->url(), 'CardInfo/Search')
                ? ['CardInfoSearch' => ['numOfMatches' => 0]]
                : ['UserInfoSearch' => ['numOfMatches' => 0, 'UserInfo' => []]])
            : Http::response('', 401, ['WWW-Authenticate' => 'Digest realm="test", nonce="nonce", qop="auth", algorithm=MD5']));
        $assignment = app(RfidService::class)->assign('999', $this->person->id, null, [], $this->actor);
        try {
            app(IsapiClient::class)->provision($this->device, $assignment, 'upsert');
            $this->fail('Un usuario ausente debió impedir el envío de la tarjeta.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('No se modificaron permisos', $exception->getMessage());
        }
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'CardInfo/SetUp'));
    }

    public function test_remote_card_owned_by_another_employee_cannot_be_overwritten_or_deleted(): void
    {
        $this->fakeDevice(remoteEmployee: 'OTHER');
        $assignment = app(RfidService::class)->assign('123', $this->person->id, null, [], $this->actor);
        foreach (['upsert', 'delete'] as $operation) {
            try {
                app(IsapiClient::class)->provision($this->device, $assignment, $operation);
                $this->fail('Una tarjeta de otro empleado no debe modificarse.');
            } catch (\RuntimeException $exception) {
                $this->assertStringContainsString('no coincide', $exception->getMessage());
            }
        }
        Http::assertNotSent(fn ($request) => $request->method() === 'PUT');
    }

    private function fakeDevice(int $writeStatus = 1, string $remoteEmployee = '001'): void
    {
        Http::fake(function ($request) use ($writeStatus, $remoteEmployee) {
            if (! $request->hasHeader('Authorization')) {
                return Http::response('', 401, ['WWW-Authenticate' => 'Digest realm="test", nonce="nonce", qop="auth", algorithm=MD5']);
            }
            if (str_contains($request->url(), 'CardInfo/Search')) {
                return Http::response(['CardInfoSearch' => ['numOfMatches' => 1, 'CardInfo' => [['employeeNo' => $remoteEmployee, 'cardNo' => '123']]]]);
            }
            if (str_contains($request->url(), 'UserInfo/Search')) {
                return Http::response(['UserInfoSearch' => ['numOfMatches' => 1, 'UserInfo' => [['employeeNo' => '001']]]]);
            }

            return Http::response(['statusCode' => $writeStatus]);
        });
    }
}
