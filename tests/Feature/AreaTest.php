<?php

namespace Tests\Feature;

use App\Livewire\AreaManager;
use App\Livewire\Workspace;
use App\Models\Area;
use App\Models\AreaReaderAssignment;
use App\Models\Company;
use App\Models\Device;
use App\Models\DeviceReader;
use App\Models\Movement;
use App\Models\Person;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\AreaOccupancy;
use App\Support\AuditLog;
use Carbon\Carbon;
use Database\Seeders\RoleSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AreaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        Carbon::setTestNow('2026-01-01 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_area_creation_and_reader_assignment_are_company_scoped(): void
    {
        $company = Company::create(['name' => 'Visible', 'short_name' => 'V']);
        $other = Company::create(['name' => 'Privada', 'short_name' => 'P']);
        $role = Role::create(['name' => 'Gestor']);
        $role->givePermissionTo(['areas.create', 'areas.edit', 'areas.assign']);
        DB::table('company_role')->insert(['company_id' => $company->id, 'role_id' => $role->id]);
        $user = User::factory()->create()->assignRole($role);
        $parent = Area::create(['name' => 'Principal', 'company_id' => $company->id]);
        $hidden = Area::create(['name' => 'Reservada', 'company_id' => $other->id]);
        $device = Device::create(['name' => 'Puerta', 'model' => 'X', 'company_id' => $company->id]);
        $reader = DeviceReader::create(['device_id' => $device->id, 'external_id' => '1']);

        $this->actingAs($user)->get('/areas')->assertOk()->assertSee('Principal')->assertDontSee('Reservada')->assertSee('Personas estimadas');
        Livewire::actingAs($user)->test(AreaManager::class)
            ->set('name', 'Subárea')->set('companyId', (string) $company->id)->set('parentId', (string) $hidden->id)
            ->call('createArea')->assertHasErrors('parentId')
            ->set('parentId', (string) $parent->id)->call('createArea')->assertHasNoErrors()
            ->call('setReaderArea', $reader->id, (string) $hidden->id)->assertHasErrors('readerArea')
            ->call('setReaderArea', $reader->id, (string) $parent->id)->assertHasNoErrors('readerArea');
        $this->assertDatabaseHas('areas', ['name' => 'Subárea', 'company_id' => $company->id, 'parent_id' => $parent->id]);
        $this->assertDatabaseHas('area_reader_assignments', ['device_reader_id' => $reader->id, 'area_id' => $parent->id, 'ended_at' => null]);

        $viewer = User::factory()->create()->givePermissionTo('areas.view');
        Livewire::actingAs($viewer)->test(AreaManager::class)->call('createArea')->assertForbidden();
    }

    public function test_occupancy_uses_configured_movements_and_includes_descendants(): void
    {
        $admin = User::factory()->create()->assignRole('Administrador');
        $this->actingAs($admin);
        $company = Company::create(['name' => 'Empresa', 'short_name' => 'E']);
        $device = Device::create(['name' => 'Puerta', 'model' => 'X', 'company_id' => $company->id]);
        $root = Area::create(['name' => 'Raíz', 'company_id' => $company->id]);
        $child = Area::create(['name' => 'Interior', 'company_id' => $company->id, 'parent_id' => $root->id]);
        $rootReader = DeviceReader::create(['device_id' => $device->id, 'external_id' => '1', 'door_name' => 'Exterior']);
        $childReader = DeviceReader::create(['device_id' => $device->id, 'external_id' => '2', 'door_name' => 'Interior']);
        $person = Person::create(['name' => 'Persona', 'employee_number' => 'P1', 'company_id' => $company->id]);
        $vehicle = Vehicle::create(['plate' => 'V1', 'description' => 'Auto', 'ownership' => 'company', 'company_id' => $company->id]);

        $this->movement($rootReader, 'old', '2026-01-01 10:01:00', ['person_id' => $person->id]);
        $component = Livewire::test(AreaManager::class);
        $component->call('setReaderArea', $rootReader->id, (string) $root->id)
            ->call('setReaderArea', $childReader->id, (string) $child->id);
        $this->assertSame(['people' => 0, 'vehicles' => 0], $this->counts()[$root->id]);

        $this->movement($rootReader, 'root', '2026-01-01 10:02:00', ['person_id' => $person->id]);
        $this->movement($childReader, 'child', '2026-01-01 10:03:00', ['person_id' => $person->id]);
        $this->movement($childReader, 'vehicle', '2026-01-01 10:03:00', ['person_id' => $person->id, 'vehicle_id' => $vehicle->id, 'card_number' => '2']);
        $this->movement($childReader, 'denied', '2026-01-01 10:04:00', ['person_id' => $person->id, 'direction' => 'exit', 'event_type' => '197151']);
        $this->movement($childReader, 'unknown', '2026-01-01 10:05:00', ['person_id' => $person->id, 'direction' => 'unknown']);
        Carbon::setTestNow('2026-01-01 10:05:30');
        $counts = $this->counts();
        $this->assertSame(['people' => 1, 'vehicles' => 1], $counts[$root->id]);
        $this->assertSame(['people' => 1, 'vehicles' => 1], $counts[$child->id]);

        $this->movement($childReader, 'exit-child', '2026-01-01 10:06:00', ['person_id' => $person->id, 'direction' => 'exit']);
        Carbon::setTestNow('2026-01-01 10:06:30');
        $this->assertSame(['people' => 1, 'vehicles' => 1], $this->counts()[$root->id]);
        $this->assertSame(['people' => 0, 'vehicles' => 1], $this->counts()[$child->id]);
        $this->movement($rootReader, 'exit-root', '2026-01-01 10:07:00', ['person_id' => $person->id, 'direction' => 'exit']);
        Carbon::setTestNow('2026-01-01 10:07:30');
        $this->assertSame(['people' => 0, 'vehicles' => 1], $this->counts()[$root->id]);
        $this->movement($childReader, 'late', '2026-01-01 10:03:30', ['person_id' => $person->id]);
        $this->assertSame(['people' => 0, 'vehicles' => 1], $this->counts()[$root->id]);
    }

    public function test_reader_reassignment_preserves_previous_period_and_device_company_change_ends_assignment(): void
    {
        $this->actingAs(User::factory()->create()->assignRole('Administrador'));
        $company = Company::create(['name' => 'Primera', 'short_name' => 'A']);
        $other = Company::create(['name' => 'Segunda', 'short_name' => 'B']);
        $device = Device::create(['name' => 'Puerta', 'model' => 'X', 'company_id' => $company->id]);
        $reader = DeviceReader::create(['device_id' => $device->id, 'external_id' => '1']);
        $one = Area::create(['name' => 'Uno', 'company_id' => $company->id]);
        $two = Area::create(['name' => 'Dos', 'company_id' => $company->id]);
        $person = Person::create(['name' => 'Persona', 'employee_number' => 'P1']);
        $component = Livewire::test(AreaManager::class)->call('setReaderArea', $reader->id, (string) $one->id);
        $this->movement($reader, 'first', '2026-01-01 10:01:00', ['person_id' => $person->id]);
        Carbon::setTestNow('2026-01-01 10:02:00');
        $component->call('setReaderArea', $reader->id, (string) $two->id);
        $this->assertSame(1, $this->counts()[$one->id]['people']);
        $this->movement($reader, 'second', '2026-01-01 10:03:00', ['person_id' => $person->id]);
        Carbon::setTestNow('2026-01-01 10:03:30');
        $this->assertSame(0, $this->counts()[$one->id]['people']);
        $this->assertSame(1, $this->counts()[$two->id]['people']);
        Carbon::setTestNow('2026-01-01 10:04:00');
        $device->update(['company_id' => $other->id]);
        $this->assertSame(0, AreaReaderAssignment::where('device_reader_id', $reader->id)->whereNull('ended_at')->count());
        $this->movement($reader, 'after-transfer', '2026-01-01 10:05:00', ['person_id' => $person->id, 'direction' => 'exit']);
        $this->assertSame(1, $this->counts()[$two->id]['people']);
    }

    public function test_reader_selector_tracks_unassignment_and_reassignment(): void
    {
        $this->actingAs(User::factory()->create()->assignRole('Administrador'));
        $company = Company::create(['name' => 'Empresa', 'short_name' => 'E']);
        $device = Device::create(['name' => 'Puerta', 'model' => 'X', 'company_id' => $company->id]);
        $reader = DeviceReader::create(['device_id' => $device->id, 'external_id' => '1']);
        $one = Area::create(['name' => 'Uno', 'company_id' => $company->id]);
        $two = Area::create(['name' => 'Dos', 'company_id' => $company->id]);
        $component = Livewire::test(AreaManager::class)
            ->call('setReaderArea', $reader->id, (string) $one->id)->assertHasNoErrors();
        $first = AreaReaderAssignment::where('device_reader_id', $reader->id)->whereNull('ended_at')->sole();
        $component->assertSeeHtml('wire:key="reader-area-select-'.$reader->id.'-'.$first->id.'"')
            ->assertSeeHtml('<option value="'.$one->id.'" selected>');

        $component->call('setReaderArea', $reader->id, '')->assertHasNoErrors()
            ->assertSeeHtml('wire:key="reader-area-select-'.$reader->id.'-unassigned"')
            ->assertSeeHtml('<option value="" selected>Sin área</option>');
        $this->assertNotNull($first->fresh()->ended_at);
        $this->assertSame(0, AreaReaderAssignment::where('device_reader_id', $reader->id)->whereNull('ended_at')->count());

        $component->call('setReaderArea', $reader->id, (string) $two->id)->assertHasNoErrors()
            ->assertSeeHtml('<option value="'.$two->id.'" selected>');
        $second = AreaReaderAssignment::where('device_reader_id', $reader->id)->whereNull('ended_at')->sole();
        $this->assertSame($two->id, $second->area_id);
        $component->assertSeeHtml('wire:key="reader-area-select-'.$reader->id.'-'.$second->id.'"')
            ->call('setReaderArea', $reader->id, (string) $one->id)->assertHasNoErrors();
        $this->assertNotNull($second->fresh()->ended_at);
        $this->assertSame($one->id, AreaReaderAssignment::where('device_reader_id', $reader->id)->whereNull('ended_at')->sole()->area_id);
    }

    public function test_paired_vehicle_readings_are_one_passage_and_future_readings_are_ignored(): void
    {
        $this->actingAs(User::factory()->create()->assignRole('Administrador'));
        $company = Company::create(['name' => 'Empresa', 'short_name' => 'E']);
        $device = Device::create(['name' => 'Carril', 'model' => 'X', 'company_id' => $company->id]);
        $area = Area::create(['name' => 'Patio', 'company_id' => $company->id]);
        $entry = DeviceReader::create(['device_id' => $device->id, 'external_id' => '1']);
        $exit = DeviceReader::create(['device_id' => $device->id, 'external_id' => '2', 'paired_reader_id' => $entry->id]);
        $entry->update(['paired_reader_id' => $exit->id]);
        $vehicle = Vehicle::create(['plate' => 'V1', 'description' => 'Auto', 'ownership' => 'company', 'company_id' => $company->id]);
        $person = Person::create(['name' => 'Persona', 'employee_number' => 'P1']);
        Livewire::test(AreaManager::class)->call('setReaderArea', $entry->id, (string) $area->id)
            ->assertSee('La pareja tiene otra área o no está configurada.')
            ->call('setReaderArea', $exit->id, (string) $area->id)
            ->assertDontSee('La pareja tiene otra área o no está configurada.');
        $this->movement($entry, 'vehicle-entry', '2026-01-01 10:01:00', ['vehicle_id' => $vehicle->id]);
        $this->movement($exit, 'vehicle-exit-reading', '2026-01-01 10:01:01', ['vehicle_id' => $vehicle->id, 'direction' => 'exit']);
        $this->movement($entry, 'employee', '2026-01-01 10:01:00', ['person_id' => $person->id, 'card_number' => null, 'event_type' => '5:1']);
        $this->assertSame(['people' => 0, 'vehicles' => 0], $this->counts()[$area->id]);
        Carbon::setTestNow('2026-01-01 10:02:00');
        $this->assertSame(['people' => 1, 'vehicles' => 1], $this->counts()[$area->id]);
    }

    public function test_occupancy_and_reader_access_are_limited_to_authorized_companies(): void
    {
        $company = Company::create(['name' => 'Visible', 'short_name' => 'V']);
        $other = Company::create(['name' => 'Oculta', 'short_name' => 'O']);
        $role = Role::create(['name' => 'Consulta de áreas']);
        $role->givePermissionTo(['areas.view', 'areas.assign']);
        DB::table('company_role')->insert(['company_id' => $company->id, 'role_id' => $role->id]);
        $user = User::factory()->create()->assignRole($role);
        $area = Area::create(['name' => 'Patio visible', 'company_id' => $company->id]);
        Area::create(['name' => 'Patio secreto', 'company_id' => $other->id]);
        $device = Device::create(['name' => 'Lector secreto', 'model' => 'X', 'company_id' => $other->id]);
        $reader = DeviceReader::create(['device_id' => $device->id, 'external_id' => '1']);
        $this->actingAs($user)->get('/areas')->assertOk()->assertSee('Patio visible')->assertDontSee('Patio secreto')->assertDontSee('Lector secreto');
        Livewire::actingAs($user)->test(AreaManager::class)->call('setReaderArea', $reader->id, (string) $area->id)->assertNotFound();
    }

    public function test_area_audit_records_follow_company_access(): void
    {
        $company = Company::create(['name' => 'Visible', 'short_name' => 'V']);
        $other = Company::create(['name' => 'Oculta', 'short_name' => 'O']);
        $role = Role::create(['name' => 'Auditor de áreas']);
        $role->givePermissionTo('audit.view');
        DB::table('company_role')->insert(['company_id' => $company->id, 'role_id' => $role->id]);
        $user = User::factory()->create()->assignRole($role);
        $area = Area::create(['name' => 'Visible', 'company_id' => $company->id]);
        $hidden = Area::create(['name' => 'Oculta', 'company_id' => $other->id]);
        $device = Device::create(['name' => 'Puerta', 'model' => 'X', 'company_id' => $company->id]);
        $reader = DeviceReader::create(['device_id' => $device->id, 'external_id' => '1']);
        $assignment = AreaReaderAssignment::create(['area_id' => $area->id, 'device_reader_id' => $reader->id, 'started_at' => now()]);

        $areas = AuditLog::query('audit', $user)->where('subject_type', Area::class)->pluck('subject_id')->all();
        $this->assertContains($area->id, $areas);
        $this->assertNotContains($hidden->id, $areas);
        $this->assertTrue(AuditLog::query('audit-devices', $user)->where('subject_type', AreaReaderAssignment::class)->where('subject_id', $assignment->id)->exists());
    }

    public function test_deep_area_totals_include_subjects_across_batches(): void
    {
        $this->actingAs(User::factory()->create()->assignRole('Administrador'));
        $company = Company::create(['name' => 'Empresa', 'short_name' => 'E']);
        $device = Device::create(['name' => 'Puerta', 'model' => 'X', 'company_id' => $company->id]);
        $reader = DeviceReader::create(['device_id' => $device->id, 'external_id' => '1']);
        $root = Area::create(['name' => 'Raíz', 'company_id' => $company->id]);
        $child = Area::create(['name' => 'Subárea', 'company_id' => $company->id, 'parent_id' => $root->id]);
        $leaf = Area::create(['name' => 'Interior', 'company_id' => $company->id, 'parent_id' => $child->id]);
        Livewire::test(AreaManager::class)->call('setReaderArea', $reader->id, (string) $leaf->id);
        foreach (range(1, 101) as $number) {
            $person = Person::create(['name' => 'Persona '.$number, 'employee_number' => (string) $number]);
            $this->movement($reader, 'person-'.$number, '2026-01-01 10:01:00', ['person_id' => $person->id, 'card_number' => (string) $number]);
        }
        Carbon::setTestNow('2026-01-01 10:02:00');
        $counts = $this->counts();
        $this->assertSame(101, $counts[$root->id]['people']);
        $this->assertSame(101, $counts[$child->id]['people']);
        $this->assertSame(101, $counts[$leaf->id]['people']);
    }

    public function test_area_dashboard_nests_subarea_totals_and_hides_other_companies(): void
    {
        $this->actingAs(User::factory()->create()->assignRole('Administrador'));
        $company = Company::create(['name' => 'Visible', 'short_name' => 'V']);
        $hidden = Company::create(['name' => 'Oculta', 'short_name' => 'O']);
        $device = Device::create(['name' => 'Puerta', 'model' => 'X', 'company_id' => $company->id]);
        $reader = DeviceReader::create(['device_id' => $device->id, 'external_id' => '1']);
        $root = Area::create(['name' => 'Planta', 'company_id' => $company->id]);
        $child = Area::create(['name' => 'Almacén', 'company_id' => $company->id, 'parent_id' => $root->id]);
        Area::create(['name' => 'Bodega secreta', 'company_id' => $hidden->id]);
        Livewire::test(AreaManager::class)->call('setReaderArea', $reader->id, (string) $child->id);
        $person = Person::create(['name' => 'Persona', 'employee_number' => '1']);
        $this->movement($reader, 'dashboard-entry', '2026-01-01 10:01:00', ['person_id' => $person->id, 'card_number' => '1']);
        Carbon::setTestNow('2026-01-01 10:02:00');
        $role = Role::create(['name' => 'Consulta de áreas']);
        $role->givePermissionTo('areas.view');
        DB::table('company_role')->insert(['company_id' => $company->id, 'role_id' => $role->id]);
        $user = User::factory()->create()->assignRole($role);

        $this->actingAs($user)->get('/areas-dashboard')->assertOk()->assertSee('Planta')->assertSee('Almacén')->assertDontSee('Bodega secreta');
        Livewire::actingAs($user)->test(Workspace::class, ['section' => 'areas-dashboard'])
            ->assertViewHas('areaDashboard', fn (array $dashboard) => $dashboard['people'] === 1
                && $dashboard['companies'][0]['areas'][0]['people'] === 1
                && $dashboard['companies'][0]['areas'][0]['subareas'][0]['people'] === 1);
        $this->actingAs(User::factory()->create())->get('/areas-dashboard')->assertForbidden();
    }

    public function test_summary_shows_company_occupancy_without_double_counting_or_exposing_other_companies(): void
    {
        $alpha = Company::create(['name' => 'Alpha', 'short_name' => 'A']);
        $beta = Company::create(['name' => 'Beta', 'short_name' => 'B']);
        $noEvents = Company::create(['name' => 'Delta', 'short_name' => 'D']);
        $empty = Company::create(['name' => 'Gamma', 'short_name' => 'G']);
        $hidden = Company::create(['name' => 'Privada', 'short_name' => 'P']);
        $root = Area::create(['name' => 'Principal', 'company_id' => $alpha->id]);
        $child = Area::create(['name' => 'Interior', 'company_id' => $alpha->id, 'parent_id' => $root->id]);
        $secondRoot = Area::create(['name' => 'Otro edificio', 'company_id' => $alpha->id]);
        $betaArea = Area::create(['name' => 'Beta', 'company_id' => $beta->id]);
        $hiddenArea = Area::create(['name' => 'Privada', 'company_id' => $hidden->id]);
        $alphaDevice = Device::create(['name' => 'Alpha', 'model' => 'X', 'company_id' => $alpha->id]);
        $betaDevice = Device::create(['name' => 'Beta', 'model' => 'X', 'company_id' => $beta->id]);
        $hiddenDevice = Device::create(['name' => 'Privada', 'model' => 'X', 'company_id' => $hidden->id]);
        $noEventsArea = Area::create(['name' => 'Sin movimientos', 'company_id' => $noEvents->id]);
        $noEventsDevice = Device::create(['name' => 'Delta', 'model' => 'X', 'company_id' => $noEvents->id]);
        $noEventsReader = DeviceReader::create(['device_id' => $noEventsDevice->id, 'external_id' => '1']);
        AreaReaderAssignment::create(['area_id' => $noEventsArea->id, 'device_reader_id' => $noEventsReader->id, 'started_at' => '2025-12-30 00:00:00']);
        $readers = [];
        foreach ([$root, $child, $secondRoot, $betaArea, $hiddenArea] as $index => $area) {
            $device = match ($area->company_id) {
                $alpha->id => $alphaDevice, $beta->id => $betaDevice, default => $hiddenDevice,
            };
            $reader = DeviceReader::create(['device_id' => $device->id, 'external_id' => (string) $index, 'door_name' => $area->name]);
            AreaReaderAssignment::create(['area_id' => $area->id, 'device_reader_id' => $reader->id, 'started_at' => '2025-12-30 00:00:00']);
            $readers[] = $reader;
        }
        $person = Person::create(['name' => 'Persona', 'employee_number' => 'P1']);
        $left = Person::create(['name' => 'Salió', 'employee_number' => 'P2']);
        $other = Person::create(['name' => 'Otra', 'employee_number' => 'P3']);
        $this->movement($readers[0], 'alpha-root', '2025-12-31 10:00:00', ['person_id' => $person->id]);
        $this->movement($readers[1], 'alpha-child', '2025-12-31 10:01:00', ['person_id' => $person->id]);
        $this->movement($readers[2], 'alpha-other', '2025-12-31 10:02:00', ['person_id' => $person->id]);
        $this->movement($readers[2], 'alpha-denied', '2025-12-31 10:10:00', ['person_id' => $person->id, 'direction' => 'exit', 'event_type' => '197151']);
        $this->movement($readers[1], 'left-entry', '2025-12-31 10:03:00', ['person_id' => $left->id, 'card_number' => '2']);
        $this->movement($readers[0], 'left-exit', '2025-12-31 10:04:00', ['person_id' => $left->id, 'card_number' => '2', 'direction' => 'exit']);
        $this->movement($readers[3], 'beta-entry', '2025-12-31 10:05:00', ['person_id' => $other->id, 'card_number' => '3']);
        $this->movement($readers[4], 'hidden-entry', '2025-12-31 10:05:00', ['person_id' => $other->id, 'card_number' => '3']);
        $role = Role::create(['name' => 'Consulta de resumen']);
        $role->givePermissionTo('movements.view');
        foreach ([$alpha, $beta, $noEvents, $empty] as $company) {
            DB::table('company_role')->insert(['company_id' => $company->id, 'role_id' => $role->id]);
        }
        $user = User::factory()->create()->assignRole($role);

        Livewire::actingAs($user)->test(Workspace::class, ['section' => 'summary'])
            ->assertViewHas('summary', fn (array $summary) => array_column($summary['companies'], 'people_inside', 'name') === [
                'Alpha' => 1, 'Beta' => 1, 'Delta' => 0, 'Gamma' => null,
            ])
            ->assertSee('Personas dentro (estimadas)')
            ->assertSee('Sin configurar')
            ->assertDontSee('Privada');
    }

    public function test_editing_area_recalculates_occupancy_and_rejects_cycles_and_cross_company_parents(): void
    {
        $this->actingAs(User::factory()->create()->assignRole('Administrador'));
        $company = Company::create(['name' => 'Empresa', 'short_name' => 'E']);
        $other = Company::create(['name' => 'Otra', 'short_name' => 'O']);
        $root = Area::create(['name' => 'Raíz', 'company_id' => $company->id]);
        $secondRoot = Area::create(['name' => 'Otra raíz', 'company_id' => $company->id]);
        $child = Area::create(['name' => 'Subárea', 'company_id' => $company->id, 'parent_id' => $root->id]);
        $leaf = Area::create(['name' => 'Interior', 'company_id' => $company->id, 'parent_id' => $child->id]);
        $foreign = Area::create(['name' => 'Ajena', 'company_id' => $other->id]);
        $device = Device::create(['name' => 'Puerta', 'model' => 'X', 'company_id' => $company->id]);
        $reader = DeviceReader::create(['device_id' => $device->id, 'external_id' => '1']);
        $person = Person::create(['name' => 'Persona', 'employee_number' => 'P1']);
        $component = Livewire::test(AreaManager::class)
            ->call('setReaderArea', $reader->id, (string) $leaf->id);
        $this->movement($reader, 'entry', '2026-01-01 10:01:00', ['person_id' => $person->id]);
        Carbon::setTestNow('2026-01-01 10:02:00');
        $this->assertSame(1, $this->counts()[$root->id]['people']);

        $component->call('editArea', $child->id)->assertSee('Editar área')
            ->set('name', '  Renombrada  ')->set('parentId', (string) $secondRoot->id)
            ->call('updateArea')->assertHasNoErrors()->assertSee('Área actualizada.');
        $this->assertDatabaseHas('areas', ['id' => $child->id, 'name' => 'Renombrada', 'parent_id' => $secondRoot->id]);
        $this->assertSame(0, $this->counts()[$root->id]['people']);
        $this->assertSame(1, $this->counts()[$secondRoot->id]['people']);
        $component->call('editArea', $secondRoot->id)
            ->set('parentId', (string) $leaf->id)->call('updateArea')->assertHasErrors('parentId')
            ->set('parentId', (string) $secondRoot->id)->call('updateArea')->assertHasErrors('parentId')
            ->set('parentId', (string) $foreign->id)->call('updateArea')->assertHasErrors('parentId')
            ->set('companyId', (string) $other->id)->call('updateArea')->assertHasErrors('companyId');
        $this->assertNull($secondRoot->fresh()->parent_id);
        $this->assertSame($company->id, $secondRoot->fresh()->company_id);
    }

    public function test_company_change_requires_unassigned_leaf_and_preserves_scoped_history(): void
    {
        $admin = User::factory()->create()->assignRole('Administrador');
        $this->actingAs($admin);
        $first = Company::create(['name' => 'Primera', 'short_name' => 'A']);
        $second = Company::create(['name' => 'Segunda', 'short_name' => 'B']);
        $area = Area::create(['name' => 'Patio', 'company_id' => $first->id]);
        $firstDevice = Device::create(['name' => 'Primera puerta', 'model' => 'X', 'company_id' => $first->id]);
        $secondDevice = Device::create(['name' => 'Segunda puerta', 'model' => 'X', 'company_id' => $second->id]);
        $firstReader = DeviceReader::create(['device_id' => $firstDevice->id, 'external_id' => '1']);
        $secondReader = DeviceReader::create(['device_id' => $secondDevice->id, 'external_id' => '1']);
        $person = Person::create(['name' => 'Persona', 'employee_number' => 'P1']);
        $component = Livewire::test(AreaManager::class)->call('setReaderArea', $firstReader->id, (string) $area->id);
        $oldAssignment = AreaReaderAssignment::where('device_reader_id', $firstReader->id)->sole();
        $this->movement($firstReader, 'first-entry', '2026-01-01 10:01:00', ['person_id' => $person->id]);
        Carbon::setTestNow('2026-01-01 10:02:00');
        $component->call('editArea', $area->id)->set('companyId', (string) $second->id)
            ->call('updateArea')->assertHasErrors('companyId');
        $this->assertSame($first->id, $area->fresh()->company_id);
        Carbon::setTestNow('2026-01-01 10:03:00');
        $component->call('setReaderArea', $firstReader->id, '')->call('updateArea')->assertHasNoErrors();
        $this->assertSame($second->id, $area->fresh()->company_id);
        $this->assertSame($first->id, $oldAssignment->fresh()->company_id);
        $this->assertSame(0, $this->counts()[$area->id]['people']);
        $this->assertDatabaseHas('movements', ['external_id' => 'first-entry', 'person_id' => $person->id]);
        Livewire::test(Workspace::class, ['section' => 'companies'])->call('deleteCompany', $first->id)->assertHasErrors('company');
        $this->assertDatabaseHas('companies', ['id' => $first->id]);

        $oldRole = Role::create(['name' => 'Auditor anterior']);
        $newRole = Role::create(['name' => 'Auditor nuevo']);
        DB::table('company_role')->insert([
            ['company_id' => $first->id, 'role_id' => $oldRole->id],
            ['company_id' => $second->id, 'role_id' => $newRole->id],
        ]);
        $oldUser = User::factory()->create()->assignRole($oldRole);
        $newUser = User::factory()->create()->assignRole($newRole);
        $this->assertTrue(AuditLog::query('audit-devices', $oldUser)->where('subject_type', AreaReaderAssignment::class)->where('subject_id', $oldAssignment->id)->exists());
        $this->assertFalse(AuditLog::query('audit-devices', $newUser)->where('subject_type', AreaReaderAssignment::class)->where('subject_id', $oldAssignment->id)->exists());

        $component->call('setReaderArea', $secondReader->id, (string) $area->id);
        $this->movement($secondReader, 'second-entry', '2026-01-01 10:04:00', ['person_id' => $person->id]);
        Carbon::setTestNow('2026-01-01 10:05:00');
        $this->assertSame(1, $this->counts()[$area->id]['people']);
        $component->call('setReaderArea', $secondReader->id, '')
            ->call('editArea', $area->id)->set('companyId', (string) $first->id)
            ->call('updateArea')->assertHasNoErrors()
            ->call('setReaderArea', $firstReader->id, (string) $area->id)->assertHasNoErrors();
        $this->assertSame($first->id, $area->fresh()->company_id);
        $this->assertSame(0, $this->counts()[$area->id]['people']);
    }

    public function test_editing_areas_requires_permission_and_access_to_both_companies(): void
    {
        $company = Company::create(['name' => 'Visible', 'short_name' => 'V']);
        $other = Company::create(['name' => 'Oculta', 'short_name' => 'O']);
        $area = Area::create(['name' => 'Visible', 'company_id' => $company->id]);
        $hidden = Area::create(['name' => 'Oculta', 'company_id' => $other->id]);
        $role = Role::create(['name' => 'Editor']);
        $role->givePermissionTo('areas.edit');
        DB::table('company_role')->insert(['company_id' => $company->id, 'role_id' => $role->id]);
        $editor = User::factory()->create()->assignRole($role);
        Livewire::actingAs($editor)->test(AreaManager::class)->call('editArea', $hidden->id)->assertNotFound();
        Livewire::actingAs($editor)->test(AreaManager::class)->call('editArea', $area->id)
            ->set('companyId', (string) $other->id)->call('updateArea')->assertHasErrors('companyId');
        $this->assertSame($company->id, $area->fresh()->company_id);
        $viewer = User::factory()->create()->givePermissionTo('areas.view');
        Livewire::actingAs($viewer)->test(AreaManager::class)->call('editArea', $area->id)->assertForbidden();
    }

    public function test_migration_retains_the_original_company_on_existing_assignments(): void
    {
        config(['database.connections.area_migration_test' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
        ]]);
        $previousConnection = DB::getDefaultConnection();
        $previousSchema = Schema::getFacadeRoot();
        DB::setDefaultConnection('area_migration_test');
        Schema::swap(DB::connection('area_migration_test')->getSchemaBuilder());
        try {
            Schema::create('companies', fn (Blueprint $table) => $table->id());
            Schema::create('device_readers', fn (Blueprint $table) => $table->id());
            $initial = require database_path('migrations/2026_12_31_000001_create_areas.php');
            $initial->up();
            DB::table('companies')->insert(['id' => 1]);
            DB::table('device_readers')->insert(['id' => 1]);
            DB::table('areas')->insert(['id' => 1, 'company_id' => 1, 'name' => 'Patio']);
            DB::table('area_reader_assignments')->insert([
                'id' => 1, 'area_id' => 1, 'device_reader_id' => 1, 'started_at' => '2026-01-01 10:00:00',
            ]);
            $migration = require database_path('migrations/2026_12_31_000002_preserve_area_company_history.php');
            $migration->up();
            $this->assertSame(1, DB::table('area_reader_assignments')->where('id', 1)->value('company_id'));
            $this->assertSame(0, DB::table('areas')->where('id', 1)->value('occupancy_after_assignment_id'));
        } finally {
            Schema::swap($previousSchema);
            DB::setDefaultConnection($previousConnection);
            DB::purge('area_migration_test');
        }
    }

    public function test_area_permissions_separate_read_create_edit_and_reader_assignment(): void
    {
        $company = Company::create(['name' => 'Empresa', 'short_name' => 'E']);
        $area = Area::create(['name' => 'Patio', 'company_id' => $company->id]);
        $device = Device::create(['name' => 'Puerta', 'model' => 'X', 'company_id' => $company->id]);
        $reader = DeviceReader::create(['device_id' => $device->id, 'external_id' => '1']);
        foreach (['view', 'create', 'edit', 'assign'] as $action) {
            $role = Role::create(['name' => 'Áreas '.$action]);
            $role->givePermissionTo('areas.'.$action);
            DB::table('company_role')->insert(['company_id' => $company->id, 'role_id' => $role->id]);
            $user = User::factory()->create()->assignRole($role);
            $this->assertTrue($user->can('areas.view'));
            $this->assertFalse($user->can('devices.view'));
            $this->assertFalse($user->can('movements.view'));
            $page = $this->actingAs($user)->get('/areas')->assertOk()->assertSee('Personas estimadas');
            foreach ([
                'create' => 'wire:submit="createArea"',
                'edit' => 'wire:click="editArea('.$area->id.')"',
                'assign' => 'wire:change="setReaderArea('.$reader->id.', $event.target.value)"',
            ] as $ability => $html) {
                if ($action === $ability) {
                    $page->assertSeeHtml($html);
                } else {
                    $page->assertDontSeeHtml($html);
                }
            }
            if ($action !== 'create') {
                Livewire::actingAs($user)->test(AreaManager::class)->call('createArea')->assertForbidden();
            }
            if ($action !== 'edit') {
                Livewire::actingAs($user)->test(AreaManager::class)->call('editArea', $area->id)->assertForbidden();
                Livewire::actingAs($user)->test(AreaManager::class)->call('updateArea')->assertForbidden();
            }
            if ($action !== 'assign') {
                Livewire::actingAs($user)->test(AreaManager::class)->call('setReaderArea', $reader->id, (string) $area->id)->assertForbidden();
            } else {
                Livewire::actingAs($user)->test(AreaManager::class)->call('setReaderArea', $reader->id, (string) $area->id)->assertHasNoErrors();
            }
        }
        $legacy = User::factory()->create()->givePermissionTo(['devices.edit', 'movements.view']);
        $this->actingAs($legacy)->get('/areas')->assertForbidden();
    }

    public function test_area_permission_migration_preserves_existing_role_and_direct_grants(): void
    {
        $editorRole = Role::create(['name' => 'Edición anterior'])->givePermissionTo(['devices.edit', 'vehicles.view']);
        $viewerRole = Role::create(['name' => 'Consulta anterior'])->givePermissionTo('movements.view');
        $direct = User::factory()->create()->givePermissionTo('devices.edit');
        $exporter = User::factory()->create()->givePermissionTo('reports.export');
        $migration = require database_path('migrations/2026_12_31_000003_add_area_permissions.php');
        $migration->up();
        $migration->up();

        $editor = User::factory()->create()->assignRole($editorRole);
        $viewer = User::factory()->create()->assignRole($viewerRole);
        foreach (['areas.view', 'areas.create', 'areas.edit', 'areas.assign'] as $permission) {
            $this->assertTrue($editor->can($permission));
            $this->assertTrue($direct->fresh()->can($permission));
        }
        $this->assertTrue($editor->can('vehicles.view'));
        $this->assertTrue($viewer->can('areas.view'));
        $this->assertFalse($viewer->can('areas.edit'));
        $this->assertTrue($exporter->fresh()->can('areas.view'));
        $this->assertFalse($exporter->fresh()->can('areas.assign'));
        $this->assertSame(4, DB::table('role_has_permissions')->where('role_id', $editorRole->id)
            ->whereIn('permission_id', DB::table('permissions')->where('name', 'like', 'areas.%')->select('id'))->count());
    }

    public function test_area_permissions_can_be_assigned_from_the_role_editor(): void
    {
        $admin = User::factory()->create()->assignRole('Administrador');
        Livewire::actingAs($admin)->test(Workspace::class, ['section' => 'users'])
            ->call('createRole')->assertSeeHtml('<legend>Áreas</legend>')->assertSee('Asignar lectores')
            ->set('roleName', 'Lector de áreas')->set('rolePermissions', ['areas.view'])
            ->call('saveRole')->assertHasNoErrors();
        $user = User::factory()->create()->assignRole('Lector de áreas');
        $this->actingAs($user)->get('/areas')->assertOk();
        $this->get('/devices')->assertForbidden();
    }

    private function counts(): array
    {
        return app(AreaOccupancy::class)->counts(Area::all());
    }

    private function movement(DeviceReader $reader, string $id, string $at, array $fields): void
    {
        Movement::create(array_replace([
            'device_id' => $reader->device_id, 'device_reader_id' => $reader->id, 'external_id' => $id,
            'card_number' => '1', 'event_type' => '198914', 'direction' => 'entry',
            'location' => 'Puerta', 'occurred_at' => $at, 'received_at' => now(), 'payload' => [],
        ], $fields));
    }
}
