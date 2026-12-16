<?php

namespace Tests\Feature;

use App\Http\Controllers\ReportController;
use App\Livewire\Workspace;
use App\Models\Company;
use App\Models\Device;
use App\Models\Movement;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ReportTest extends TestCase
{
    use RefreshDatabase;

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
