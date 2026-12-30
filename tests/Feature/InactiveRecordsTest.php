<?php

namespace Tests\Feature;

use App\Livewire\Workspace;
use App\Models\Company;
use App\Models\Group;
use App\Models\Person;
use App\Models\RfidTag;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\RfidService;
use Database\Seeders\RoleSeeder;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class InactiveRecordsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    public function test_menu_exposes_inactive_sections_with_existing_permissions(): void
    {
        $operator = User::factory()->create()->assignRole('Administrador');
        $company = Company::create(['name' => 'Empresa de flotilla', 'short_name' => 'EF']);
        $this->assertSame(
            ['inactive-summary', 'inactive-people', 'inactive-vehicles', 'inactive-rfid', 'inactive-groups'],
            array_values(Workspace::menuGroupsFor($operator)['Inactivos']),
        );
        $this->actingAs($operator)->get('/inactive-people')->assertOk()->assertSee('Personal inactivo');
        $this->get('/inactive-vehicles')->assertOk()->assertSee('Vehículos inactivos');

        $auditor = User::factory()->create()->assignRole('Auditor');
        $this->assertArrayNotHasKey('Inactivos', Workspace::menuGroupsFor($auditor));
        $this->actingAs($auditor)->get('/inactive-people')->assertForbidden();
        $this->get('/inactive-vehicles')->assertForbidden();
    }

    public function test_inactive_summary_counts_inactive_people_vehicles_and_rfid_by_permission(): void
    {
        $admin = User::factory()->create()->assignRole('Administrador');
        $active = Person::create(['employee_number' => 'A-1', 'name' => 'Activa']);
        Person::create(['employee_number' => 'I-1', 'name' => 'Inactiva', 'active' => false]);
        Person::create(['employee_number' => 'I-2', 'name' => 'Inactiva dos', 'active' => false]);
        Vehicle::create(['plate' => 'ACT-1', 'description' => 'Activo']);
        Vehicle::create(['plate' => 'OFF-1', 'description' => 'Inactivo', 'active' => false]);
        $rfid = app(RfidService::class);
        $rfid->assign('100', $active->id, null, [], $admin);
        $rfid->revoke($rfid->assign('200', $active->id, null, [], $admin)->id);
        RfidTag::create(['number' => '300']);
        RfidTag::create(['number' => '400', 'removed_at' => now()]);
        Group::create(['name' => 'Vigente', 'source' => 'hikcentral', 'hikcentral_index_code' => 'org-a']);
        Group::create(['name' => 'Borrado', 'source' => 'hikcentral', 'hikcentral_index_code' => 'org-b', 'removed_at' => now()]);

        Livewire::actingAs($admin)->test(Workspace::class, ['section' => 'inactive-summary'])
            ->assertViewHas('inactiveSummary', [
                'people' => ['total' => 2, 'of' => 3],
                'vehicles' => ['total' => 1, 'of' => 2],
                'rfid' => ['total' => 3, 'of' => 4, 'removed' => 1, 'revoked' => 1, 'unassigned' => 1],
                'groups' => ['total' => 1, 'of' => 2],
            ])
            ->assertSeeInOrder(['RFID inactivos', '3', 'Grupos inactivos', '1', 'Personas inactivas', '2', 'Vehículos inactivos', '1']);

        $auditor = User::factory()->create()->assignRole('Auditor');
        $this->actingAs($auditor)->get('/inactive-summary')->assertForbidden();
    }

    public function test_dashboard_does_not_show_active_people_or_vehicle_cards(): void
    {
        $operator = User::factory()->create()->assignRole('Operador');
        $this->actingAs($operator)->get('/summary')->assertOk()
            ->assertDontSee('Personas activas')->assertDontSee('Vehículos activos')
            ->assertSee('Entradas de personas hoy')->assertSee('Salidas de vehículos hoy');
    }

    public function test_personnel_lists_and_search_keep_active_and_inactive_people_separate(): void
    {
        $operator = User::factory()->create()->assignRole('Operador');
        $company = Company::create(['name' => 'Empresa personal', 'short_name' => 'EP']);
        DB::table('company_role')->insert(['company_id' => $company->id, 'role_id' => Role::findByName('Operador', 'web')->id]);
        $active = Person::create(['employee_number' => 'ON-001', 'name' => 'Persona activa', 'active' => true, 'company_id' => $company->id]);
        $inactive = Person::create(['employee_number' => 'OFF-001', 'name' => 'Persona inactiva', 'active' => false, 'company_id' => $company->id]);

        foreach (['people' => $active, 'inactive-people' => $inactive] as $section => $expected) {
            $component = Livewire::actingAs($operator)->test(Workspace::class, ['section' => $section])
                ->assertViewHas('rows', fn ($rows) => $rows->pluck('id')->all() === [$expected->id])
                ->set('search', '001')
                ->assertViewHas('rows', fn ($rows) => $rows->pluck('id')->all() === [$expected->id]);
            $component->set('search', $expected->active ? 'OFF-001' : 'ON-001')
                ->assertViewHas('rows', fn ($rows) => $rows->isEmpty());
        }

        Livewire::actingAs($operator)->test(Workspace::class, ['section' => 'inactive-people'])
            ->assertDontSeeHtml('wire:click="createPerson"')
            ->call('editPerson', $inactive->id)->assertSet('active', false)
            ->set('active', true)->call('savePerson')->assertHasNoErrors()
            ->assertViewHas('rows', fn ($rows) => $rows->isEmpty());
        $this->assertTrue($inactive->fresh()->active);
    }

    public function test_vehicle_lists_support_deactivation_and_reactivation(): void
    {
        $operator = User::factory()->create()->assignRole('Operador');
        $company = Company::create(['name' => 'Empresa vehicular', 'short_name' => 'EV']);
        DB::table('company_role')->insert(['company_id' => $company->id, 'role_id' => Role::findByName('Operador', 'web')->id]);
        $details = ['brand' => 'Toyota', 'model' => 'Hilux', 'version' => 'SR', 'color' => 'Blanco', 'ownership' => 'company', 'description' => 'Camioneta', 'company_id' => $company->id];
        $active = Vehicle::create($details + ['plate' => 'ACT-001']);
        $inactive = Vehicle::create($details + ['plate' => 'INA-001', 'active' => false]);
        $this->assertTrue($active->fresh()->active);

        foreach (['vehicles' => $active, 'inactive-vehicles' => $inactive] as $section => $expected) {
            Livewire::actingAs($operator)->test(Workspace::class, ['section' => $section])
                ->assertViewHas('rows', fn ($rows) => $rows->pluck('id')->all() === [$expected->id])
                ->set('search', '001')
                ->assertViewHas('rows', fn ($rows) => $rows->pluck('id')->all() === [$expected->id])
                ->set('search', $expected->plate === 'ACT-001' ? 'INA-001' : 'ACT-001')
                ->assertViewHas('rows', fn ($rows) => $rows->isEmpty());
        }

        Livewire::actingAs($operator)->test(Workspace::class, ['section' => 'vehicles'])
            ->call('editVehicle', $active->id)->assertSet('active', true)
            ->set('active', false)->call('saveVehicle')->assertHasNoErrors()
            ->assertViewHas('rows', fn ($rows) => $rows->isEmpty());
        $this->assertFalse($active->fresh()->active);

        Livewire::actingAs($operator)->test(Workspace::class, ['section' => 'inactive-vehicles'])
            ->assertDontSeeHtml('wire:click="createVehicle"')
            ->call('editVehicle', $inactive->id)->assertSet('active', false)
            ->set('active', true)->call('saveVehicle')->assertHasNoErrors()
            ->assertViewHas('rows', fn ($rows) => $rows->pluck('id')->all() === [$active->id]);
        $this->assertTrue($inactive->fresh()->active);
    }

    public function test_vehicle_ownership_is_shown_in_both_lists_and_legacy_records_can_be_classified(): void
    {
        $operator = User::factory()->create()->assignRole('Administrador');
        $company = Company::create(['name' => 'Empresa legacy', 'short_name' => 'EL']);
        $details = ['brand' => 'Toyota', 'model' => 'Hilux', 'version' => 'SR', 'color' => 'Blanco', 'description' => 'Camioneta'];
        $legacy = Vehicle::create($details + ['plate' => 'OLD-001']);
        Vehicle::create($details + ['plate' => 'PER-001', 'ownership' => 'personal']);
        Vehicle::create($details + ['plate' => 'EMP-001', 'ownership' => 'company', 'company_id' => $company->id, 'active' => false]);
        Vehicle::create($details + ['plate' => 'OLD-OFF', 'active' => false]);

        Livewire::actingAs($operator)->test(Workspace::class, ['section' => 'vehicles'])
            ->assertSee('Sin clasificar')->assertSee('Falta definir si el vehículo es personal o de la empresa')->assertSeeHtml('<td>Personal</td>')
            ->call('editVehicle', $legacy->id)->assertSet('vehicleOwnership', '')
            ->set('vehicleOwnership', 'company')->set('vehicleCompanyId', (string) $company->id)->call('saveVehicle')->assertHasNoErrors()
            ->assertSeeHtml('<td>De la empresa</td>')->assertDontSee('Falta definir si el vehículo es personal o de la empresa')
            ->call('createVehicle')->assertSet('vehicleOwnership', '');
        $this->assertSame('company', $legacy->fresh()->ownership);

        Livewire::actingAs($operator)->test(Workspace::class, ['section' => 'inactive-vehicles'])
            ->assertSeeHtml('<td>De la empresa</td>')->assertSee('Sin clasificar: definir personal/empresa');
    }

    public function test_vehicle_type_links_show_only_active_matching_vehicles(): void
    {
        $admin = User::factory()->create()->assignRole('Administrador');
        $company = Company::create(['name' => 'Empresa', 'short_name' => 'EM']);
        $personal = Vehicle::create(['plate' => 'PERSONAL-1', 'description' => 'Personal', 'ownership' => 'personal']);
        $companyVehicle = Vehicle::create(['plate' => 'EMPRESA-1', 'description' => 'Empresa', 'ownership' => 'company', 'company_id' => $company->id]);
        $legacy = Vehicle::create(['plate' => 'LEGACY-1', 'description' => 'Sin clasificar']);
        Vehicle::create(['plate' => 'INACTIVO-1', 'description' => 'Inactivo', 'ownership' => 'personal', 'active' => false]);

        $this->assertContains('personal-vehicles', Workspace::menuGroupsFor($admin)['Operativos']);
        $this->assertContains('company-vehicles', Workspace::menuGroupsFor($admin)['Operativos']);
        Livewire::actingAs($admin)->test(Workspace::class, ['section' => 'vehicles'])
            ->assertViewHas('rows', fn ($rows) => $rows->pluck('id')->sort()->values()->all() === collect([$personal->id, $companyVehicle->id, $legacy->id])->sort()->values()->all());
        foreach (['personal-vehicles' => $personal, 'company-vehicles' => $companyVehicle] as $section => $expected) {
            Livewire::actingAs($admin)->test(Workspace::class, ['section' => $section])
                ->assertViewHas('rows', fn ($rows) => $rows->pluck('id')->all() === [$expected->id])
                ->set('search', 'NO-EXISTE')
                ->assertViewHas('rows', fn ($rows) => $rows->isEmpty());
        }

        $auditor = User::factory()->create()->assignRole('Auditor');
        $this->actingAs($auditor)->get('/personal-vehicles')->assertForbidden();
        $this->get('/company-vehicles')->assertForbidden();
    }

    public function test_personal_vehicles_show_current_assigned_people_with_company_scope(): void
    {
        $admin = User::factory()->create()->assignRole('Administrador');
        $operator = User::factory()->create()->assignRole('Operador');
        $alpha = Company::create(['name' => 'Alfa', 'short_name' => 'AL']);
        $beta = Company::create(['name' => 'Beta', 'short_name' => 'BE']);
        DB::table('company_role')->insert(['company_id' => $alpha->id, 'role_id' => Role::findByName('Operador', 'web')->id]);
        $vehicle = Vehicle::create(['plate' => 'PER-1', 'description' => 'Personal', 'ownership' => 'personal', 'economic_number' => 'ECO-123']);
        Vehicle::create(['plate' => 'SIN-ASIGNAR', 'description' => 'Personal', 'ownership' => 'personal']);
        $visible = Person::create(['employee_number' => 'A-1', 'name' => 'Persona Alfa', 'company_id' => $alpha->id]);
        $hidden = Person::create(['employee_number' => 'B-1', 'name' => 'Persona Beta', 'company_id' => $beta->id]);
        $revoked = Person::create(['employee_number' => 'A-2', 'name' => 'Persona Revocada', 'company_id' => $alpha->id]);
        $service = app(RfidService::class);
        $service->assign('1001', $visible->id, $vehicle->id, [], $admin);
        $service->assign('1002', $visible->id, $vehicle->id, [], $admin);
        $service->assign('1003', $hidden->id, $vehicle->id, [], $admin);
        $service->revoke($service->assign('1004', $revoked->id, $vehicle->id, [], $admin)->id);

        $response = $this->actingAs($admin)->get('/personal-vehicles')->assertOk()
            ->assertSeeHtml('<th>Personal asignado</th>')->assertDontSeeHtml('<th>Número económico</th>')
            ->assertSeeHtml('<td>Persona Alfa, Persona Beta</td>')->assertDontSee('Persona Revocada')
            ->assertDontSeeHtml('<td>ECO-123</td>');
        $document = new DOMDocument;
        @$document->loadHTML('<?xml encoding="UTF-8">'.$response->getContent());
        $xpath = new DOMXPath($document);
        $this->assertSame('—', $xpath->query('//tr[td[2]="SIN-ASIGNAR"]/td[3]')->item(0)->textContent);
        $this->get('/vehicles')->assertOk()->assertSeeHtml('<th>Número económico</th>')->assertSeeHtml('<td>ECO-123</td>');
        $this->actingAs($operator)->get('/personal-vehicles')->assertOk()
            ->assertSeeHtml('<td>Persona Alfa</td>')->assertDontSee('Persona Beta')->assertDontSee('Persona Revocada');
    }
}
