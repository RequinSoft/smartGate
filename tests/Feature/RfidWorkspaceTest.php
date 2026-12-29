<?php

namespace Tests\Feature;

use App\Livewire\Workspace;
use App\Models\Company;
use App\Models\Device;
use App\Models\Person;
use App\Models\Provisioning;
use App\Models\RfidAssignment;
use App\Models\RfidTag;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\RfidService;
use Database\Seeders\RoleSeeder;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class RfidWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        Queue::fake();
    }

    public function test_rfid_catalog_registration_is_separate_from_assignments(): void
    {
        $operator = User::factory()->create()->assignRole('Operador');
        $company = Company::create(['name' => 'Empresa RFID', 'short_name' => 'RF']);
        DB::table('company_role')->insert(['company_id' => $company->id, 'role_id' => Role::findByName('Operador', 'web')->id]);
        $this->assertSame(['summary', 'people-events', 'vehicle-events'], Workspace::menuGroupsFor($operator)['Panel']);
        $this->assertNotContains('vehicle-events', Workspace::menuGroupsFor($operator)['Operativos']);
        $this->assertContains('rfid-tags', Workspace::menuGroupsFor($operator)['Operativos']);
        $this->assertContains('rfid', Workspace::menuGroupsFor($operator)['Operativos']);
        $component = Livewire::actingAs($operator)->test(Workspace::class, ['section' => 'rfid-tags'])
            ->assertDontSee('rfid-modal-title')
            ->call('createRfid')->assertSee('rfid-modal-title')->assertSet('showRfidModal', true)
            ->set('number', 'ABC')->call('saveRfid')->assertHasErrors('number')->assertSet('showRfidModal', true)
            ->set('number', '000123')->call('saveRfid')->assertHasNoErrors()
            ->assertSet('showRfidModal', false)->assertSet('number', '')->assertSee('000123');
        $this->assertDatabaseHas('rfid_tags', ['number' => '000123']);
        $this->assertDatabaseCount('rfid_assignments', 0);
        $this->assertDatabaseCount('provisionings', 0);
        Queue::assertNothingPushed();
        $component->call('createRfid')->set('number', '000123')->call('saveRfid')->assertHasErrors('number')
            ->call('closeRfidModal')->assertHasNoErrors()->assertSet('showRfidModal', false)->assertSet('number', '')
            ->set('search', '999')->assertViewHas('rows', fn ($rows) => $rows->isEmpty());
    }

    public function test_assignment_modal_uses_registered_rfid_and_preserves_history_and_revocation(): void
    {
        $operator = User::factory()->create()->assignRole('Operador');
        $company = Company::create(['name' => 'Empresa RFID', 'short_name' => 'RF']);
        DB::table('company_role')->insert(['company_id' => $company->id, 'role_id' => Role::findByName('Operador', 'web')->id]);
        $person = Person::create(['employee_number' => 'E-1', 'name' => 'Persona RFID', 'company_id' => $company->id]);
        RfidTag::create(['number' => '000123', 'company_id' => $company->id]);
        $component = Livewire::actingAs($operator)->test(Workspace::class, ['section' => 'rfid'])
            ->assertDontSee('assignment-modal-title')
            ->call('createAssignment')->assertSet('showAssignmentModal', true)->assertSee('000123')
            ->set('number', '999')->set('personId', (string) $person->id)->call('assign')->assertHasErrors('number')
            ->assertSet('showAssignmentModal', true)
            ->set('number', '000123')->call('assign')->assertHasNoErrors()
            ->assertSet('showAssignmentModal', false)->assertSee('Persona RFID')->assertSee('Activa');
        $this->assertDatabaseCount('rfid_tags', 1);
        $this->assertDatabaseCount('rfid_assignments', 1);
        $assignmentId = RfidAssignment::firstOrFail()->id;
        $component->call('createAssignment')->set('number', '000123')->set('personId', (string) $person->id)
            ->call('assign')->assertHasErrors('number')->assertSet('showAssignmentModal', true)
            ->call('closeAssignmentModal')->assertHasNoErrors()->assertSet('number', '')->assertSet('personId', '')
            ->call('revoke', $assignmentId)->assertHasNoErrors();
        $this->assertDatabaseMissing('rfid_assignments', ['id' => $assignmentId, 'revoked_at' => null]);
    }

    public function test_rfid_catalog_shows_current_accessible_vehicle_or_an_empty_cell(): void
    {
        $alpha = Company::create(['name' => 'Alfa', 'short_name' => 'AL']);
        $beta = Company::create(['name' => 'Beta', 'short_name' => 'BE']);
        DB::table('company_role')->insert(['company_id' => $alpha->id, 'role_id' => Role::findByName('Operador', 'web')->id]);
        $operator = User::factory()->create()->assignRole('Operador');
        $admin = User::factory()->create()->assignRole('Administrador');
        $service = app(RfidService::class);
        $person = Person::create(['employee_number' => 'A', 'name' => 'Persona', 'company_id' => $alpha->id]);
        $vehicle = Vehicle::create(['plate' => 'ALFA-1', 'description' => 'Alfa', 'ownership' => 'company', 'company_id' => $alpha->id]);
        $personal = Vehicle::create(['plate' => 'PERSONAL-1', 'description' => 'Personal', 'ownership' => 'personal']);
        $assigned = RfidTag::create(['number' => '101', 'company_id' => $alpha->id]);
        $service->assign($assigned->number, null, $vehicle->id, [], $admin);
        $personalTag = RfidTag::create(['number' => '102', 'company_id' => $alpha->id]);
        $service->assign($personalTag->number, $person->id, $personal->id, [], $admin);
        $reserved = RfidTag::create(['number' => '103', 'company_id' => $alpha->id]);
        $reservedVehicle = Vehicle::create(['plate' => 'ALFA-2', 'description' => 'Reservado', 'ownership' => 'company', 'company_id' => $alpha->id, 'hikcentral_rfid_tag_id' => $reserved->id]);
        $service->assign($reserved->number, null, $reservedVehicle->id, [], $admin);
        $reservedOnly = RfidTag::create(['number' => '104', 'company_id' => $alpha->id]);
        Vehicle::create(['plate' => 'ALFA-3', 'description' => 'Reservado', 'ownership' => 'company', 'company_id' => $alpha->id, 'hikcentral_rfid_tag_id' => $reservedOnly->id]);
        $revoked = RfidTag::create(['number' => '105', 'company_id' => $alpha->id]);
        $service->revoke($service->assign($revoked->number, null, $vehicle->id, [], $admin)->id);
        $personOnly = RfidTag::create(['number' => '106', 'company_id' => $alpha->id]);
        $service->assign($personOnly->number, $person->id, null, [], $admin);
        $free = RfidTag::create(['number' => '107', 'company_id' => $alpha->id]);
        $otherCompany = RfidTag::create(['number' => '108', 'company_id' => $alpha->id]);
        Vehicle::create(['plate' => 'BETA-1', 'description' => 'Beta', 'ownership' => 'company', 'company_id' => $beta->id, 'hikcentral_rfid_tag_id' => $otherCompany->id]);

        $component = Livewire::actingAs($operator)->test(Workspace::class, ['section' => 'rfid-tags'])
            ->assertSee('Vehículo asignado')->assertDontSee('BETA-1');
        $document = new DOMDocument;
        $document->loadHTML($component->html(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);
        foreach ([
            $assigned->id => 'ALFA-1',
            $personalTag->id => 'PERSONAL-1',
            $reserved->id => 'ALFA-2',
            $reservedOnly->id => 'ALFA-3',
            $revoked->id => '',
            $personOnly->id => '',
            $free->id => '',
            $otherCompany->id => '',
        ] as $id => $plate) {
            $cell = $xpath->query('//tr[@*[name()="wire:key"]="rfid-tag-'.$id.'"]/td[3]');
            $this->assertCount(1, $cell);
            $this->assertSame($plate, trim($cell->item(0)->textContent));
        }

        Livewire::actingAs($admin)->test(Workspace::class, ['section' => 'rfid-tags'])->assertSee('BETA-1');
    }

    public function test_rfid_catalog_and_assignment_modal_require_rfid_permission(): void
    {
        $auditor = User::factory()->create()->assignRole('Auditor');
        $this->actingAs($auditor)->get('/rfid-tags')->assertForbidden();
        $this->get('/rfid')->assertForbidden();
        foreach (['createRfid', 'saveRfid', 'createAssignment', 'assign'] as $action) {
            Livewire::actingAs($auditor)->test(Workspace::class, ['section' => 'movements'])
                ->call($action)->assertForbidden();
        }
        $this->assertDatabaseCount('rfid_tags', 0);
    }

    public function test_assignment_modal_filters_people_and_lists_only_available_tags_and_vehicles(): void
    {
        $admin = User::factory()->create()->assignRole('Administrador');
        $ana = Person::create(['employee_number' => 'A', 'name' => 'Ana García']);
        Person::create(['employee_number' => 'B', 'name' => 'Beatriz Torres']);
        Person::create(['employee_number' => 'C', 'name' => 'Ana inactiva', 'active' => false]);
        $service = app(RfidService::class);
        $free = RfidTag::create(['number' => '0001']);
        $service->assign('0002', $ana->id, null, [], $admin);
        $reserved = RfidTag::create(['number' => '0003']);
        Vehicle::create(['plate' => 'RESERVED', 'description' => 'Reservado', 'hikcentral_rfid_tag_id' => $reserved->id]);
        RfidTag::create(['number' => '0004', 'removed_at' => now()]);
        $pending = $service->assign('0005', $ana->id, null, [], $admin);
        $service->revoke($pending->id);
        $device = Device::create(['name' => 'Puerta', 'model' => 'Test']);
        Provisioning::create(['rfid_assignment_id' => $pending->id, 'device_id' => $device->id, 'operation' => 'delete', 'status' => 'pending']);
        $completed = $service->assign('0006', $ana->id, null, [], $admin);
        $service->revoke($completed->id);
        Provisioning::create(['rfid_assignment_id' => $completed->id, 'device_id' => $device->id, 'operation' => 'delete', 'status' => 'applied']);
        $vehicle = Vehicle::create(['plate' => 'AVAILABLE', 'description' => 'Libre', 'ownership' => 'company']);
        $occupied = Vehicle::create(['plate' => 'OCCUPIED', 'description' => 'Ocupado', 'ownership' => 'company']);
        $service->assign('0007', null, $occupied->id, [], $admin);
        $revokedVehicle = Vehicle::create(['plate' => 'REVOKED', 'description' => 'Revocado', 'ownership' => 'company']);
        $revoked = $service->assign('0008', null, $revokedVehicle->id, [], $admin);
        $service->revoke($revoked->id);
        Vehicle::create(['plate' => 'INACTIVE', 'description' => 'Inactivo', 'active' => false, 'ownership' => 'company']);

        $component = Livewire::actingAs($admin)->test(Workspace::class, ['section' => 'rfid'])
            ->call('createAssignment')
            ->assertViewHas('rfidTags', fn ($tags) => $tags->pluck('number')->all() === ['0001', '0006', '0008'])
            ->assertViewHas('vehicles', fn ($vehicles) => $vehicles->pluck('plate')->all() === ['AVAILABLE', 'REVOKED'])
            ->assertSee('Buscar persona por nombre')
            ->set('personSearch', 'García')
            ->assertViewHas('assignmentPeople', fn ($people) => $people->pluck('name')->all() === ['Ana García'])
            ->set('personId', (string) $ana->id)
            ->set('personSearch', 'Torres')->assertSet('personId', '')
            ->assertViewHas('assignmentPeople', fn ($people) => $people->pluck('name')->all() === ['Beatriz Torres']);

        $service->assign('0009', null, $vehicle->id, [], $admin);
        $component->set('number', $free->number)->set('personId', '')->set('vehicleId', (string) $vehicle->id)
            ->call('assign')->assertHasErrors('vehicleId');
        $this->assertDatabaseMissing('rfid_assignments', ['rfid_tag_id' => $free->id]);
    }

    public function test_assignment_filters_keep_company_access_restrictions(): void
    {
        $alpha = Company::create(['name' => 'Alfa', 'short_name' => 'AL']);
        $beta = Company::create(['name' => 'Beta', 'short_name' => 'BE']);
        DB::table('company_role')->insert(['company_id' => $alpha->id, 'role_id' => Role::findByName('Operador', 'web')->id]);
        $operator = User::factory()->create()->assignRole('Operador');
        Person::create(['employee_number' => 'A', 'name' => 'Ana Alfa', 'company_id' => $alpha->id]);
        Person::create(['employee_number' => 'B', 'name' => 'Ana Beta', 'company_id' => $beta->id]);
        RfidTag::create(['number' => '100', 'company_id' => $alpha->id]);
        RfidTag::create(['number' => '200', 'company_id' => $beta->id]);
        Vehicle::create(['plate' => 'ALFA', 'description' => 'Alfa', 'ownership' => 'company', 'company_id' => $alpha->id]);
        Vehicle::create(['plate' => 'BETA', 'description' => 'Beta', 'ownership' => 'company', 'company_id' => $beta->id]);

        Livewire::actingAs($operator)->test(Workspace::class, ['section' => 'rfid'])
            ->call('createAssignment')->set('personSearch', 'Ana')
            ->assertViewHas('assignmentPeople', fn ($people) => $people->pluck('name')->all() === ['Ana Alfa'])
            ->assertViewHas('rfidTags', fn ($tags) => $tags->pluck('number')->all() === ['100'])
            ->assertViewHas('vehicles', fn ($vehicles) => $vehicles->pluck('plate')->all() === ['ALFA']);
    }
}
