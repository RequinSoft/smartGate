<?php

namespace Tests\Feature;

use App\Livewire\Workspace;
use App\Models\Company;
use App\Models\Device;
use App\Models\Person;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\RfidService;
use App\Support\Permissions;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class GranularPermissionsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    public function test_read_only_access_hides_actions_and_keeps_photos_company_scoped(): void
    {
        Storage::fake('local');
        $company = Company::create(['name' => 'Visible', 'short_name' => 'V']);
        $other = Company::create(['name' => 'Otra', 'short_name' => 'O']);
        $role = Role::create(['name' => 'Consulta']);
        DB::table('company_role')->insert(['company_id' => $company->id, 'role_id' => $role->id]);
        $user = User::factory()->create()->assignRole($role)->givePermissionTo(['people.view', 'vehicles.view', 'rfid.view']);
        Storage::disk('local')->put('people/p.jpg', 'photo');
        Storage::disk('local')->put('vehicles/v.jpg', 'photo');
        $person = Person::create(['name' => 'Visible', 'employee_number' => 'P1', 'company_id' => $company->id, 'hikcentral_photo_path' => 'people/p.jpg']);
        $vehicle = Vehicle::create(['plate' => 'V1', 'description' => 'Visible', 'ownership' => 'company', 'company_id' => $company->id, 'photo_path' => 'vehicles/v.jpg']);
        $hidden = Vehicle::create(['plate' => 'V2', 'description' => 'Oculto', 'ownership' => 'company', 'company_id' => $other->id, 'photo_path' => 'vehicles/v.jpg']);

        $this->actingAs($user)->get('/people')->assertOk()->assertDontSeeHtml('wire:click="createPerson"')->assertDontSeeHtml('wire:click="editPerson('.$person->id.')"');
        $this->get('/vehicles')->assertOk()->assertSeeHtml('<td>V1</td>')->assertDontSeeHtml('<td>V2</td>')->assertDontSeeHtml('wire:click="deleteVehicle('.$vehicle->id.')"');
        $this->get(route('people.photo', $person))->assertOk();
        $this->get(route('vehicles.photo', $vehicle))->assertOk();
        $this->get(route('vehicles.photo', $hidden))->assertNotFound();
        Livewire::actingAs($user)->test(Workspace::class, ['section' => 'people'])->call('createPerson')->assertForbidden();
        Livewire::actingAs($user)->test(Workspace::class, ['section' => 'vehicles'])->call('deleteVehicle', $vehicle->id)->assertForbidden();
        Livewire::actingAs($user)->test(Workspace::class, ['section' => 'rfid'])->call('createAssignment')->assertForbidden();
    }

    public function test_actions_imply_read_and_status_changes_do_not_require_editing(): void
    {
        $company = Company::create(['name' => 'Visible', 'short_name' => 'V']);
        $other = Company::create(['name' => 'Otra', 'short_name' => 'O']);
        $role = Role::create(['name' => 'Bajas']);
        $role->givePermissionTo('people.deactivate');
        DB::table('company_role')->insert(['company_id' => $company->id, 'role_id' => $role->id]);
        $user = User::factory()->create()->assignRole($role)->givePermissionTo('vehicles.deactivate');
        $person = Person::create(['name' => 'Persona', 'employee_number' => 'P1', 'company_id' => $company->id]);
        $vehicle = Vehicle::create(['plate' => 'V1', 'description' => 'Visible', 'ownership' => 'company', 'company_id' => $company->id]);
        $hidden = Person::create(['name' => 'Ajena', 'employee_number' => 'P2', 'company_id' => $other->id]);

        $this->assertTrue($user->can('people.view'));
        $this->assertTrue($user->can('vehicles.view'));
        $this->assertFalse($user->can('people.edit'));
        $this->actingAs($user)->get('/people')->assertOk()->assertSee('Desactivar')->assertDontSeeHtml('wire:click="editPerson('.$person->id.')"');
        Livewire::actingAs($user)->test(Workspace::class, ['section' => 'people'])->call('editPerson', $person->id)->assertForbidden();
        Livewire::actingAs($user)->test(Workspace::class, ['section' => 'people'])->call('setPersonActive', $hidden->id, false)->assertNotFound();
        Livewire::actingAs($user)->test(Workspace::class, ['section' => 'people'])->call('setPersonActive', $person->id, false)->assertHasNoErrors();
        Livewire::actingAs($user)->test(Workspace::class, ['section' => 'vehicles'])->call('setVehicleActive', $vehicle->id, false)->assertHasNoErrors();
        $this->assertFalse($person->fresh()->active);
        $this->assertFalse($vehicle->fresh()->active);
        Livewire::actingAs($user)->test(Workspace::class, ['section' => 'inactive-people'])->call('setPersonActive', $person->id, true)->assertForbidden();
    }

    public function test_status_changes_keep_rfid_safeguards_and_reactivation_is_separate(): void
    {
        $company = Company::create(['name' => 'Visible', 'short_name' => 'V']);
        $role = Role::create(['name' => 'Estados']);
        $role->givePermissionTo(['people.deactivate', 'people.reactivate']);
        DB::table('company_role')->insert(['company_id' => $company->id, 'role_id' => $role->id]);
        $user = User::factory()->create()->assignRole($role);
        $admin = User::factory()->create()->assignRole('Administrador');
        $person = Person::create(['name' => 'Persona', 'employee_number' => 'P1', 'company_id' => $company->id]);
        $service = app(RfidService::class);
        $assignment = $service->assign('100', $person->id, null, [], $admin);
        Livewire::actingAs($user)->test(Workspace::class, ['section' => 'people'])
            ->call('setPersonActive', $person->id, false)->assertHasErrors('person');
        $this->assertTrue($person->fresh()->active);
        $service->revoke($assignment->id);
        Livewire::actingAs($user)->test(Workspace::class, ['section' => 'people'])
            ->call('setPersonActive', $person->id, false)->assertHasNoErrors();
        Livewire::actingAs($user)->test(Workspace::class, ['section' => 'inactive-people'])
            ->call('setPersonActive', $person->id, true)->assertHasNoErrors();
        $this->assertTrue($person->fresh()->active);
    }

    public function test_edit_permissions_cannot_be_used_to_forge_status_changes(): void
    {
        $company = Company::create(['name' => 'Visible', 'short_name' => 'V']);
        $role = Role::create(['name' => 'Edicion']);
        $role->givePermissionTo(['people.edit', 'vehicles.edit', 'devices.edit']);
        DB::table('company_role')->insert(['company_id' => $company->id, 'role_id' => $role->id]);
        $user = User::factory()->create()->assignRole($role);
        $person = Person::create(['name' => 'Persona', 'employee_number' => 'P1', 'company_id' => $company->id]);
        $vehicle = Vehicle::create(['plate' => 'V1', 'description' => 'Visible', 'brand' => 'Ford', 'model' => 'A', 'version' => '1', 'color' => 'Azul', 'ownership' => 'company', 'company_id' => $company->id]);
        $device = Device::create(['name' => 'Lector', 'model' => 'A', 'company_id' => $company->id]);

        Livewire::actingAs($user)->test(Workspace::class, ['section' => 'people'])->call('editPerson', $person->id)
            ->set('active', false)->call('savePerson')->assertForbidden();
        Livewire::actingAs($user)->test(Workspace::class, ['section' => 'vehicles'])->call('editVehicle', $vehicle->id)
            ->set('active', false)->call('saveVehicle')->assertForbidden();
        Livewire::actingAs($user)->test(Workspace::class, ['section' => 'devices'])->call('editDevice', $device->id)
            ->set('readEnabled', true)->call('saveDevice')->assertForbidden();
        $this->assertTrue($person->fresh()->active);
        $this->assertTrue($vehicle->fresh()->active);
        $this->assertFalse($device->fresh()->read_enabled);
    }

    public function test_device_deactivation_and_rfid_revocation_are_independent_actions(): void
    {
        $company = Company::create(['name' => 'Visible', 'short_name' => 'V']);
        $role = Role::create(['name' => 'Revocaciones']);
        $role->givePermissionTo(['devices.deactivate', 'rfid.revoke']);
        DB::table('company_role')->insert(['company_id' => $company->id, 'role_id' => $role->id]);
        $user = User::factory()->create()->assignRole($role);
        $admin = User::factory()->create()->assignRole('Administrador');
        $person = Person::create(['name' => 'Persona', 'employee_number' => 'P1', 'company_id' => $company->id]);
        $device = Device::create(['name' => 'Lector', 'model' => 'A', 'company_id' => $company->id, 'read_enabled' => true]);
        $assignment = app(RfidService::class)->assign('100', $person->id, null, [], $admin);

        Livewire::actingAs($user)->test(Workspace::class, ['section' => 'devices'])
            ->call('setDeviceEnabled', $device->id, 'read_enabled', false)->assertHasNoErrors();
        $this->assertFalse($device->fresh()->read_enabled);
        Livewire::actingAs($user)->test(Workspace::class, ['section' => 'devices'])
            ->call('setDeviceEnabled', $device->id, 'read_enabled', true)->assertForbidden();
        Livewire::actingAs($user)->test(Workspace::class, ['section' => 'rfid'])
            ->call('revoke', $assignment->id)->assertHasNoErrors();
        $this->assertNotNull($assignment->fresh()->revoked_at);
        Livewire::actingAs($user)->test(Workspace::class, ['section' => 'rfid'])
            ->call('createAssignment')->assertForbidden();
    }

    public function test_migration_expands_role_and_direct_grants_without_retaining_legacy_permissions(): void
    {
        $legacy = Permission::findOrCreate('people.manage', 'web');
        $oldIntegration = Permission::findOrCreate('integrations.manage', 'web');
        $oldSettings = Permission::findOrCreate('settings.manage', 'web');
        $role = Role::create(['name' => 'Rol anterior']);
        $role->givePermissionTo([$legacy, $oldIntegration]);
        $roleUser = User::factory()->create()->assignRole($role);
        $directUser = User::factory()->create()->givePermissionTo($legacy);
        $mixedUser = User::factory()->create()->assignRole($role)->givePermissionTo($oldSettings);
        $migration = require database_path('migrations/2026_12_28_000003_stratify_permissions.php');
        $migration->up();

        foreach (Permissions::LEGACY['people.manage'] as $permission) {
            $this->assertTrue($roleUser->fresh()->hasPermissionTo($permission));
            $this->assertTrue($directUser->fresh()->hasDirectPermission($permission));
        }
        $this->assertDatabaseMissing('permissions', ['name' => 'people.manage', 'guard_name' => 'web']);
        $this->assertFalse($directUser->fresh()->can('vehicles.view'));
        $this->assertTrue($mixedUser->fresh()->can('integrations.configure'));
        $this->assertTrue($mixedUser->fresh()->can('settings.integration'));
        $this->assertFalse($roleUser->fresh()->can('settings.integration'));
    }

    public function test_login_and_home_navigate_to_a_section_the_user_can_read(): void
    {
        $user = User::factory()->create(['password' => 'a-secure-password'])->givePermissionTo('people.view');
        $this->post('/login', ['email' => $user->email, 'password' => 'a-secure-password'])->assertRedirect('/people');
        $this->get('/')->assertRedirect('/people');
        $this->get('/dashboard')->assertRedirect('/people');
        $this->get('/people')->assertOk()->assertSeeHtml('href="'.route('people').'" class="brand"');
    }

    public function test_migration_preserves_every_legacy_role_and_direct_grant(): void
    {
        $users = [];
        foreach (Permissions::LEGACY as $legacy => $permissions) {
            $permission = Permission::findOrCreate($legacy, 'web');
            $role = Role::create(['name' => 'legacy-'.$legacy]);
            $role->givePermissionTo($permission);
            $users[$legacy] = [
                User::factory()->create()->assignRole($role),
                User::factory()->create()->givePermissionTo($permission),
            ];
        }
        $migration = require database_path('migrations/2026_12_28_000003_stratify_permissions.php');
        $migration->up();

        foreach (Permissions::LEGACY as $legacy => $permissions) {
            foreach ($permissions as $permission) {
                $this->assertTrue($users[$legacy][0]->fresh()->hasPermissionTo($permission));
                $this->assertTrue($users[$legacy][1]->fresh()->hasDirectPermission($permission));
            }
            $this->assertDatabaseMissing('permissions', ['name' => $legacy, 'guard_name' => 'web']);
        }
    }
}
