<?php

namespace Tests\Feature;

use App\Http\Controllers\ReportController;
use App\Livewire\Workspace;
use App\Models\Company;
use App\Models\Device;
use App\Models\Movement;
use App\Models\Person;
use App\Models\User;
use App\Models\Vehicle;
use Database\Seeders\RoleSeeder;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_panel_contains_person_and_vehicle_movement_searches(): void
    {
        $this->seed(RoleSeeder::class);
        $user = User::factory()->create()->assignRole('Auditor');
        foreach (['movements', 'movements-people', 'movements-vehicles'] as $section) {
            $document = new DOMDocument;
            @$document->loadHTML($this->actingAs($user)->get('/'.$section)->assertOk()->getContent());
            $xpath = new DOMXPath($document);
            $submenu = "//nav//details[contains(concat(' ', normalize-space(@class), ' '), ' nav-submenu ')][.//a[@href='".route('movements')."']]";
            $this->assertSame(1, $xpath->query($submenu.'[@open]')->length);
            $this->assertSame(1, $xpath->query($submenu.'//a[@href="'.route($section).'" and @aria-current="page"]')->length);
            $this->assertSame(1, $xpath->query($submenu.'/ancestor::details[summary/span="Panel"]')->length);
            foreach (['movements', 'movements-people', 'movements-vehicles'] as $link) {
                $this->assertSame(1, $xpath->query($submenu.'//a[@href="'.route($link).'"]')->length);
            }
        }
        $restricted = User::factory()->create();
        $this->actingAs($restricted)->get('/movements-people')->assertForbidden();
        $this->get('/movements-vehicles')->assertForbidden();
    }

    public function test_person_and_vehicle_searches_show_historical_tags_and_respect_company_scope(): void
    {
        $this->seed(RoleSeeder::class);
        $alpha = Company::create(['name' => 'Alfa', 'short_name' => 'AL']);
        $beta = Company::create(['name' => 'Beta', 'short_name' => 'BE']);
        $role = Role::findByName('Auditor', 'web');
        DB::table('company_role')->insert(['company_id' => $alpha->id, 'role_id' => $role->id]);
        $user = User::factory()->create()->assignRole($role);
        $person = Person::create(['employee_number' => 'A', 'name' => 'Persona Alfa', 'company_id' => $alpha->id]);
        $otherPerson = Person::create(['employee_number' => 'B', 'name' => 'Persona Beta', 'company_id' => $beta->id]);
        $vehicle = Vehicle::create(['plate' => 'ALFA-1', 'description' => 'Alfa', 'ownership' => 'company', 'company_id' => $alpha->id]);
        $otherVehicle = Vehicle::create(['plate' => 'BETA-1', 'description' => 'Beta', 'ownership' => 'company', 'company_id' => $beta->id]);
        $device = Device::create(['name' => 'Caseta Alfa', 'model' => 'Test', 'company_id' => $alpha->id]);
        $hiddenDevice = Device::create(['name' => 'Caseta Beta', 'model' => 'Test', 'company_id' => $beta->id]);
        $record = fn (string $id, array $fields) => Movement::create(array_replace([
            'device_id' => $device->id, 'external_id' => $id, 'event_type' => '5:1', 'direction' => 'entry',
            'location' => 'Acceso', 'occurred_at' => '2026-10-15 12:00:00', 'received_at' => now(), 'payload' => [],
        ], $fields));
        $personOld = $record('p1', ['person_id' => $person->id, 'card_number' => 'P-OLD']);
        $personNew = $record('p2', ['person_id' => $person->id, 'card_number' => 'P-NEW']);
        $record('p3', ['person_id' => $otherPerson->id, 'card_number' => 'P-OTHER']);
        $record('p4', ['person_id' => $person->id, 'card_number' => 'P-HIDDEN', 'device_id' => $hiddenDevice->id]);
        $record('p5', ['person_id' => $person->id, 'card_number' => 'P-OUTSIDE', 'occurred_at' => '2026-10-16 00:00:00']);
        $vehicleOld = $record('v1', ['vehicle_id' => $vehicle->id, 'card_number' => 'V-OLD']);
        $vehicleNew = $record('v2', ['vehicle_id' => $vehicle->id, 'card_number' => 'V-NEW']);
        $record('v3', ['vehicle_id' => $otherVehicle->id, 'card_number' => 'V-OTHER']);

        $people = Livewire::actingAs($user)->test(Workspace::class, ['section' => 'movements-people'])
            ->assertViewHas('rows', fn ($rows) => $rows === null)->assertDontSee('Exportar CSV')
            ->call('applyFilters')->assertHasErrors('person')
            ->set('from', '2026-10-15')->set('to', '2026-10-15')->set('person', (string) $person->id)
            ->call('applyFilters')->assertHasNoErrors()->assertSee('Exportar CSV')
            ->assertViewHas('rows', fn ($rows) => $rows->pluck('id')->all() === [$personNew->id, $personOld->id])
            ->assertSee('P-OLD')->assertSee('P-NEW')->assertDontSee('P-HIDDEN')->assertDontSee('P-OUTSIDE');
        $people->set('person', (string) $otherPerson->id)->call('applyFilters')->assertHasErrors('person')
            ->assertViewHas('rows', fn ($rows) => $rows->pluck('id')->all() === [$personNew->id, $personOld->id]);

        $vehicles = Livewire::actingAs($user)->test(Workspace::class, ['section' => 'movements-vehicles'])
            ->assertViewHas('rows', fn ($rows) => $rows === null)
            ->call('applyFilters')->assertHasErrors('vehicle')
            ->set('from', '2026-10-15')->set('to', '2026-10-15')->set('vehicle', (string) $vehicle->id)
            ->set('person', (string) $otherPerson->id)->set('card', 'V-OTHER')
            ->call('applyFilters')->assertHasNoErrors()
            ->assertViewHas('rows', fn ($rows) => $rows->pluck('id')->all() === [$vehicleNew->id, $vehicleOld->id])
            ->assertSee('V-OLD')->assertSee('V-NEW')->assertDontSee('V-OTHER');
        $vehicles->set('vehicle', (string) $otherVehicle->id)->call('applyFilters')->assertHasErrors('vehicle');

        $csv = $this->actingAs($user)->get(route('reports.movements', [
            'from' => '2026-10-15', 'to' => '2026-10-15', 'vehicle' => $vehicle->id,
        ]))->assertOk()->streamedContent();
        $this->assertStringContainsString('V-OLD', $csv);
        $this->assertStringContainsString('V-NEW', $csv);
        $this->assertStringNotContainsString('V-OTHER', $csv);
    }

    public function test_report_includes_full_end_day_and_escapes_formulas(): void
    {
        $this->seed(RoleSeeder::class);
        $user = User::factory()->create()->assignRole('Auditor');
        $company = Company::create(['name' => 'Empresa reportes', 'short_name' => 'ER']);
        $otherCompany = Company::create(['name' => 'Empresa no autorizada', 'short_name' => 'ENA']);
        DB::table('company_role')->insert(['role_id' => Role::findByName('Auditor', 'web')->id, 'company_id' => $company->id]);
        $device = Device::create(['name' => '=danger', 'model' => 'Test', 'base_url' => 'https://192.0.2.30', 'username' => 'u', 'password' => 'p', 'location' => 'Norte', 'company_id' => $company->id]);
        $otherDevice = Device::create(['name' => 'Dispositivo restringido', 'model' => 'Test', 'company_id' => $otherCompany->id]);
        foreach (['2026-10-15 23:59:59', '2026-10-16 00:00:00'] as $index => $time) {
            Movement::create(['device_id' => $device->id, 'external_id' => (string) $index, 'event_type' => '5:1', 'direction' => 'unknown', 'location' => 'Norte', 'occurred_at' => $time, 'received_at' => now(), 'payload' => []]);
        }
        Movement::create(['device_id' => $otherDevice->id, 'external_id' => 'restricted', 'event_type' => '5:1', 'direction' => 'unknown', 'location' => 'Sur', 'occurred_at' => '2026-10-15 12:00:00', 'received_at' => now(), 'payload' => []]);
        $response = $this->actingAs($user)->get('/reports/movements.csv?from=2026-10-15&to=2026-10-15')->assertOk()->assertDownload('movimientos.csv');
        $csv = $response->streamedContent();
        $this->assertStringContainsString('2026-10-15 23:59:59', $csv);
        $this->assertStringNotContainsString('2026-10-16', $csv);
        $this->assertStringContainsString("'=danger", $csv);
        $this->assertStringNotContainsString('Dispositivo restringido', $csv);
        $this->assertDatabaseHas('activity_log', ['description' => 'report.export']);
    }

    public function test_invalid_dates_are_rejected(): void
    {
        $this->seed(RoleSeeder::class);
        $user = User::factory()->create()->assignRole('Auditor');
        $this->actingAs($user)->getJson('/reports/movements.csv?from=2026-10-16&to=2026-10-15')
            ->assertUnprocessable()->assertJsonValidationErrors('to');
    }

    public function test_csv_cells_with_whitespace_before_formulas_are_escaped(): void
    {
        $this->assertSame("' \t=cmd()", ReportController::safeCell(" \t=cmd()"));
        $this->assertSame('000123', ReportController::safeCell('000123'));
    }

    public function test_invalid_livewire_filters_show_errors_without_breaking_the_page(): void
    {
        $this->seed(RoleSeeder::class);
        $user = User::factory()->create()->assignRole('Auditor');
        Livewire::actingAs($user)->test(Workspace::class, ['section' => 'movements'])
            ->set('from', '2026-10-16')->set('to', '2026-10-15')
            ->call('applyFilters')->assertHasErrors('to')
            ->assertSee('No se pudo completar la operación.');
    }
}
