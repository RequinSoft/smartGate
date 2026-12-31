<?php

namespace Tests\Feature;

use App\Livewire\Workspace;
use App\Models\Company;
use App\Models\Device;
use App\Models\Movement;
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

    public function test_vehicle_editor_assigns_responsible_to_imported_rfid_and_preserves_history(): void
    {
        $admin = User::factory()->create()->assignRole('Administrador');
        $company = Company::create(['name' => 'Empresa', 'short_name' => 'E']);
        $person = Person::create(['employee_number' => 'P1', 'name' => 'Responsable', 'company_id' => $company->id]);
        $vehicle = Vehicle::create([
            'plate' => 'PER-1', 'description' => 'Auto', 'ownership' => 'personal',
            'brand' => 'Ford', 'model' => 'Fiesta', 'version' => 'SE', 'color' => 'Azul',
        ]);
        $tag = RfidTag::create(['number' => '00123', 'company_id' => $company->id]);
        $vehicle->update(['hikcentral_rfid_tag_id' => $tag->id]);
        $old = app(RfidService::class)->assignHikCentralVehicleTag($tag->number, $vehicle, $admin);
        $device = Device::create(['name' => 'Puerta', 'model' => 'X']);
        $movement = Movement::create([
            'device_id' => $device->id, 'external_id' => 'before', 'rfid_assignment_id' => $old->id,
            'vehicle_id' => $vehicle->id, 'event_type' => '198914', 'direction' => 'entry',
            'location' => 'Puerta', 'occurred_at' => now()->subMinute(), 'received_at' => now(), 'payload' => [],
        ]);

        Livewire::actingAs($admin)->test(Workspace::class, ['section' => 'personal-vehicles'])
            ->call('editVehicle', $vehicle->id)->assertSee('Persona responsable de los RFID')
            ->set('vehicleResponsibleId', (string) $person->id)->call('saveVehicle')
            ->assertHasNoErrors()->assertSet('showVehicleModal', false)->assertSee('Responsable')
            ->call('editVehicle', $vehicle->id)->assertSet('vehicleResponsibleId', (string) $person->id)
            ->call('saveVehicle')->assertHasNoErrors();
        $this->assertNotNull($old->fresh()->revoked_at);
        $this->assertNull($old->fresh()->person_id);
        $this->assertSame(2, $vehicle->assignments()->count());
        $this->assertDatabaseHas('rfid_assignments', ['vehicle_id' => $vehicle->id, 'person_id' => $person->id, 'active_tag_id' => $tag->id]);
        $this->assertSame($old->id, $movement->fresh()->rfid_assignment_id);
        $this->assertNull($movement->fresh()->person_id);
        Queue::assertNothingPushed();
        $this->actingAs($admin)->get('/rfid')->assertOk()->assertSee('Responsable');
    }

    public function test_responsible_change_requires_rfid_permission_and_visible_active_person(): void
    {
        $admin = User::factory()->create()->assignRole('Administrador');
        $company = Company::create(['name' => 'Visible', 'short_name' => 'V']);
        $other = Company::create(['name' => 'Otra', 'short_name' => 'O']);
        $person = Person::create(['employee_number' => 'P1', 'name' => 'Actual', 'company_id' => $company->id]);
        $hidden = Person::create(['employee_number' => 'P2', 'name' => 'Oculta', 'company_id' => $other->id]);
        $inactive = Person::create(['employee_number' => 'P3', 'name' => 'Inactiva', 'company_id' => $company->id, 'active' => false]);
        $vehicle = Vehicle::create(['plate' => 'PER-1', 'description' => 'Auto', 'ownership' => 'personal', 'brand' => 'Ford', 'model' => 'Fiesta', 'version' => 'SE', 'color' => 'Azul']);
        $assignment = app(RfidService::class)->assign('123', $person->id, $vehicle->id, [], $admin);
        $role = Role::create(['name' => 'Editor de vehículos']);
        $role->givePermissionTo(['vehicles.edit', 'rfid.assign']);
        DB::table('company_role')->insert(['company_id' => $company->id, 'role_id' => $role->id]);
        $user = User::factory()->create()->assignRole($role);
        Livewire::actingAs($user)->test(Workspace::class, ['section' => 'vehicles'])
            ->call('editVehicle', $vehicle->id)->assertDontSee('Oculta')->assertDontSee('Inactiva')
            ->set('vehicleResponsibleId', (string) $hidden->id)->call('saveVehicle')->assertHasErrors('vehicleResponsibleId')
            ->set('vehicleResponsibleId', (string) $inactive->id)->call('saveVehicle')->assertHasErrors('vehicleResponsibleId');
        $role->revokePermissionTo('rfid.assign');
        Livewire::actingAs($user)->test(Workspace::class, ['section' => 'vehicles'])
            ->call('editVehicle', $vehicle->id)->call('saveVehicle')->assertHasNoErrors()
            ->call('editVehicle', $vehicle->id)->set('vehicleResponsibleId', (string) $hidden->id)
            ->call('saveVehicle')->assertForbidden();
        $this->assertNull($assignment->fresh()->revoked_at);
    }

    public function test_responsible_change_with_device_provisioning_rolls_back_vehicle_changes(): void
    {
        $admin = User::factory()->create()->assignRole('Administrador');
        $person = Person::create(['employee_number' => 'P1', 'name' => 'Actual']);
        $next = Person::create(['employee_number' => 'P2', 'name' => 'Nueva']);
        $vehicle = Vehicle::create(['plate' => 'PER-1', 'description' => 'Auto', 'ownership' => 'personal', 'brand' => 'Ford', 'model' => 'Fiesta', 'version' => 'SE', 'color' => 'Azul']);
        $device = Device::create(['name' => 'Puerta', 'model' => 'X', 'write_enabled' => true]);
        $assignment = app(RfidService::class)->assign('123', $person->id, $vehicle->id, [$device->id], $admin);
        Livewire::actingAs($admin)->test(Workspace::class, ['section' => 'vehicles'])
            ->call('editVehicle', $vehicle->id)->set('vehicleColor', 'Rojo')
            ->set('vehicleResponsibleId', (string) $next->id)->call('saveVehicle')->assertHasErrors('vehicleResponsibleId');
        $this->assertSame('Azul', $vehicle->fresh()->color);
        $this->assertNull($assignment->fresh()->revoked_at);
        $this->assertSame($person->id, $assignment->fresh()->person_id);
    }

    public function test_all_local_vehicle_tags_change_responsible_atomically(): void
    {
        $admin = User::factory()->create()->assignRole('Administrador');
        $current = Person::create(['employee_number' => 'P1', 'name' => 'Actual']);
        $next = Person::create(['employee_number' => 'P2', 'name' => 'Nueva']);
        $vehicle = Vehicle::create(['plate' => 'PER-1', 'description' => 'Auto', 'ownership' => 'personal', 'brand' => 'Ford', 'model' => 'Fiesta', 'version' => 'SE', 'color' => 'Azul']);
        $service = app(RfidService::class);
        $first = $service->assign('100', $current->id, $vehicle->id, [], $admin);
        $second = $service->assignHikCentralVehicleTag('200', $vehicle, $admin);
        $second->tag->update(['removed_at' => now()]);
        $component = Livewire::actingAs($admin)->test(Workspace::class, ['section' => 'vehicles'])
            ->call('editVehicle', $vehicle->id)->set('vehicleResponsibleId', (string) $next->id)
            ->call('saveVehicle')->assertHasErrors('vehicleResponsibleId');
        $this->assertNull($first->fresh()->revoked_at);
        $this->assertNull($second->fresh()->revoked_at);
        $this->assertSame(2, $vehicle->assignments()->count());
        $second->tag->update(['removed_at' => null]);
        $component->call('saveVehicle')->assertHasNoErrors();
        $this->assertNotNull($first->fresh()->revoked_at);
        $this->assertNotNull($second->fresh()->revoked_at);
        $this->assertSame([$next->id, $next->id], $vehicle->assignments()->whereNull('revoked_at')->pluck('person_id')->all());
        Queue::assertNothingPushed();
    }

    public function test_vehicle_menu_groups_the_general_and_filtered_links(): void
    {
        $admin = User::factory()->create()->assignRole('Administrador');
        foreach (['vehicles', 'personal-vehicles', 'company-vehicles'] as $section) {
            $html = $this->actingAs($admin)->get('/'.$section)->assertOk()->getContent();
            $document = new DOMDocument;
            @$document->loadHTML($html);
            $xpath = new DOMXPath($document);
            $submenu = "//nav//details[contains(concat(' ', normalize-space(@class), ' '), ' nav-submenu ')]";
            $this->assertSame(1, $xpath->query($submenu.'[@open]')->length);
            foreach (['vehicles', 'personal-vehicles', 'company-vehicles'] as $link) {
                $this->assertSame(1, $xpath->query($submenu.'//a[@href="'.route($link).'"]')->length);
            }
            $this->assertSame(1, $xpath->query($submenu.'//a[@href="'.route($section).'" and @aria-current="page"]')->length);
        }

        $auditor = User::factory()->create()->assignRole('Auditor');
        $this->actingAs($auditor)->get('/audit')->assertOk()->assertDontSee('href="'.route('vehicles').'"', false);
    }

    public function test_rfid_views_group_current_assignments_and_unassigned_tags(): void
    {
        $admin = User::factory()->create()->assignRole('Administrador');
        $operator = User::factory()->create()->assignRole('Operador');
        $alpha = Company::create(['name' => 'Alfa', 'short_name' => 'AL']);
        $beta = Company::create(['name' => 'Beta', 'short_name' => 'BE']);
        DB::table('company_role')->insert(['company_id' => $alpha->id, 'role_id' => Role::findByName('Operador', 'web')->id]);
        $visible = Person::create(['employee_number' => 'A', 'name' => 'Persona Alfa', 'company_id' => $alpha->id]);
        $hidden = Person::create(['employee_number' => 'B', 'name' => 'Persona Beta', 'company_id' => $beta->id]);
        $personal = Vehicle::create(['plate' => 'PER-1', 'description' => 'Personal', 'ownership' => 'personal']);
        $vehicle = Vehicle::create(['plate' => 'EMP-1', 'description' => 'Empresa', 'ownership' => 'company', 'company_id' => $alpha->id]);
        $service = app(RfidService::class);
        foreach (['100', '200', '300', '400', '500', '600', '700'] as $number) {
            RfidTag::create(['number' => $number, 'company_id' => $alpha->id]);
        }
        RfidTag::create(['number' => '800', 'company_id' => $beta->id]);
        RfidTag::create(['number' => '900', 'company_id' => $alpha->id, 'removed_at' => now()]);
        RfidTag::where('number', '200')->update(['for_vehicles' => true]);
        $service->assign('100', $visible->id, null, [], $admin);
        $service->assign('200', $visible->id, $personal->id, [], $admin);
        $service->assign('300', null, $vehicle->id, [], $admin);
        $service->revoke($service->assign('400', $visible->id, null, [], $admin)->id);
        $service->assign('600', $hidden->id, null, [], $admin);
        RfidTag::where('number', '600')->update(['company_id' => $alpha->id]);
        Vehicle::create(['plate' => 'RESERVA', 'description' => 'Reservado', 'ownership' => 'company', 'company_id' => $alpha->id, 'hikcentral_rfid_tag_id' => RfidTag::where('number', '700')->value('id')]);

        foreach ([
            'rfid-tags' => ['700', '600', '500', '400', '300', '200', '100'],
            'rfid-tags-people' => ['100'],
            'rfid-tags-vehicles' => ['300', '200'],
            'rfid-tags-unassigned' => ['700', '500', '400'],
        ] as $section => $expected) {
            Livewire::actingAs($operator)->test(Workspace::class, ['section' => $section])
                ->assertViewHas('rows', function ($rows) use ($expected, $section) {
                    $this->assertSame($expected, $rows->pluck('number')->all(), $section);

                    return true;
                })
                ->set('search', '200')
                ->assertViewHas('rows', fn ($rows) => $rows->pluck('number')->all() === (in_array('200', $expected) ? ['200'] : []));
        }
        $this->actingAs($operator)->get('/rfid-tags-people')->assertOk()
            ->assertSeeHtml('<td>Persona Alfa</td>')->assertDontSee('Persona Beta');
        $this->get('/rfid-tags-unassigned')->assertOk()->assertSee('RESERVA')
            ->assertSee('reservada para HikCentral');

        $component = Livewire::actingAs($operator)->test(Workspace::class, ['section' => 'rfid-tags-unassigned'])
            ->call('createRfid')->assertSee('Empresa')
            ->set('number', '111')->set('rfidCompanyId', (string) $alpha->id)
            ->call('saveRfid')->assertHasNoErrors()->assertSee('111');
        $this->assertDatabaseHas('rfid_tags', ['number' => '111', 'company_id' => $alpha->id]);

        foreach (['rfid-tags', 'rfid-tags-people', 'rfid-tags-vehicles', 'rfid-tags-unassigned'] as $section) {
            $document = new DOMDocument;
            @$document->loadHTML($this->actingAs($operator)->get('/'.$section)->assertOk()->getContent());
            $xpath = new DOMXPath($document);
            $submenu = "//nav//details[contains(concat(' ', normalize-space(@class), ' '), ' nav-submenu ')][.//a[@href='".route('rfid-tags')."']]";
            $this->assertSame(1, $xpath->query($submenu.'[@open]')->length);
            $this->assertSame(1, $xpath->query($submenu.'//a[@href="'.route($section).'" and @aria-current="page"]')->length);
        }
        $auditor = User::factory()->create()->assignRole('Auditor');
        foreach (['rfid-tags-people', 'rfid-tags-vehicles', 'rfid-tags-unassigned'] as $section) {
            $this->actingAs($auditor)->get('/'.$section)->assertForbidden();
        }
    }

    public function test_vehicle_rfid_view_shows_economic_number_and_visible_current_responsibles(): void
    {
        $admin = User::factory()->create()->assignRole('Administrador');
        $operator = User::factory()->create()->assignRole('Operador');
        $alpha = Company::create(['name' => 'Alfa', 'short_name' => 'AL']);
        $beta = Company::create(['name' => 'Beta', 'short_name' => 'BE']);
        DB::table('company_role')->insert(['company_id' => $alpha->id, 'role_id' => Role::findByName('Operador', 'web')->id]);
        $visible = Person::create(['employee_number' => 'A', 'name' => 'Persona Alfa', 'company_id' => $alpha->id]);
        $hidden = Person::create(['employee_number' => 'B', 'name' => 'Persona Beta', 'company_id' => $beta->id]);
        $revoked = Person::create(['employee_number' => 'C', 'name' => 'Persona Revocada', 'company_id' => $alpha->id]);
        $vehicle = Vehicle::create(['plate' => 'PER-1', 'description' => 'Personal', 'ownership' => 'personal', 'economic_number' => 'ECO-001']);
        $companyVehicle = Vehicle::create(['plate' => 'EMP-1', 'description' => 'Empresa', 'ownership' => 'company', 'company_id' => $alpha->id]);
        $service = app(RfidService::class);
        $service->assignHikCentralVehicleTag('9001', $vehicle, $admin);
        RfidTag::where('number', '9001')->update(['company_id' => $alpha->id]);
        $service->assign('9002', $visible->id, $vehicle->id, [], $admin);
        $service->assign('9003', $hidden->id, $vehicle->id, [], $admin);
        $service->revoke($service->assign('9004', $revoked->id, $vehicle->id, [], $admin)->id);
        $service->assign('9005', $visible->id, $vehicle->id, [], $admin);
        $service->assign('9006', null, $companyVehicle->id, [], $admin);

        $response = $this->actingAs($operator)->get('/rfid-tags-vehicles')->assertOk()
            ->assertSeeHtml('<th>Número económico</th>')->assertSeeHtml('<th>Persona asignada</th>')
            ->assertDontSee('Persona Beta')->assertDontSee('Persona Revocada');
        $document = new DOMDocument;
        @$document->loadHTML('<?xml encoding="UTF-8">'.$response->getContent());
        $xpath = new DOMXPath($document);
        $this->assertSame('ECO-001', $xpath->query('//tr[td[1]="9001"]/td[4]')->item(0)->textContent);
        $this->assertSame('Persona Alfa', $xpath->query('//tr[td[1]="9001"]/td[5]')->item(0)->textContent);
        $this->assertSame('', $xpath->query('//tr[td[1]="9006"]/td[4]')->item(0)->textContent);
        $this->assertSame('', $xpath->query('//tr[td[1]="9006"]/td[5]')->item(0)->textContent);

        $this->actingAs($admin)->get('/rfid-tags-vehicles')->assertOk()
            ->assertSeeHtml('<td>Persona Alfa, Persona Beta</td>')->assertDontSee('Persona Revocada');
        $this->get('/rfid-tags')->assertOk()->assertDontSeeHtml('<th>Número económico</th>');
    }

    public function test_rfid_catalog_registration_is_separate_from_assignments(): void
    {
        $operator = User::factory()->create()->assignRole('Operador');
        $company = Company::create(['name' => 'Empresa RFID', 'short_name' => 'RF']);
        DB::table('company_role')->insert(['company_id' => $company->id, 'role_id' => Role::findByName('Operador', 'web')->id]);
        $this->assertSame(['summary', 'people-events', 'vehicle-events', 'movements', 'movements-people', 'movements-vehicles'], Workspace::menuGroupsFor($operator)['Panel']);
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
