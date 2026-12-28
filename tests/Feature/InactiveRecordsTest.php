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

    public function test_dashboard_counts_only_active_people_and_vehicles(): void
    {
        $operator = User::factory()->create()->assignRole('Operador');
        $company = Company::create(['name' => 'Empresa panel', 'short_name' => 'EP']);
        DB::table('company_role')->insert(['company_id' => $company->id, 'role_id' => Role::findByName('Operador', 'web')->id]);
        Person::create(['employee_number' => 'ON-001', 'name' => 'Activo', 'active' => true, 'company_id' => $company->id]);
        Person::create(['employee_number' => 'OFF-001', 'name' => 'Inactivo', 'active' => false, 'company_id' => $company->id]);
        Vehicle::create(['plate' => 'ON-001', 'description' => 'Activo', 'active' => true, 'ownership' => 'company', 'company_id' => $company->id]);
        Vehicle::create(['plate' => 'OFF-001', 'description' => 'Inactivo', 'active' => false, 'ownership' => 'company', 'company_id' => $company->id]);

        $this->actingAs($operator)->get('/summary')->assertOk()
            ->assertSee('<span>Personas activas</span><strong>1</strong>', false)
            ->assertSee('<span>Vehículos activos</span><strong>1</strong>', false);

        Person::where('active', true)->update(['active' => false]);
        Vehicle::where('active', true)->update(['active' => false]);
        $this->get('/summary')->assertOk()
            ->assertSee('<span>Personas activas</span><strong>0</strong>', false)
            ->assertSee('<span>Vehículos activos</span><strong>0</strong>', false);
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
}
