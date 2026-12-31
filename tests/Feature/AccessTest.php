<?php

namespace Tests\Feature;

use App\Livewire\Workspace;
use App\Models\Company;
use App\Models\Device;
use App\Models\Group;
use App\Models\HikCentralDevice;
use App\Models\Movement;
use App\Models\Person;
use App\Models\RfidTag;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\ExportHikCentralVehicle;
use App\Services\RfidService;
use App\Support\Audit;
use App\Support\Permissions;
use Database\Seeders\RoleSeeder;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    public function test_every_page_requires_authentication(): void
    {
        foreach (array_keys(Workspace::SECTIONS) as $section) {
            $this->get('/'.$section)->assertRedirect('/login');
        }
        $this->get('/reports/movements.csv')->assertRedirect('/login');
        $this->get('/login')->assertOk()->assertSee('Iniciar sesión');
    }

    public function test_admin_can_render_all_sections(): void
    {
        $admin = User::factory()->create()->assignRole('Administrador');
        foreach (array_keys(Workspace::SECTIONS) as $section) {
            $this->actingAs($admin)->get('/'.$section)->assertOk();
        }
    }

    public function test_panel_links_use_livewire_navigation(): void
    {
        $admin = User::factory()->create()->assignRole('Administrador');
        $content = $this->actingAs($admin)->get('/vehicle-events')->assertOk()->getContent();

        $this->assertSame(3, substr_count($content, ' wire:navigate '));
        $document = new DOMDocument;
        @$document->loadHTML($content);
        $xpath = new DOMXPath($document);
        foreach (['summary', 'people-events', 'vehicle-events'] as $section) {
            $link = $xpath->query('//nav//a[@href="'.route($section).'"]')->item(0);
            $this->assertNotNull($link);
            $this->assertTrue($link->hasAttribute('wire:navigate'));
        }
    }

    public function test_auditor_cannot_modify_personnel_through_livewire(): void
    {
        $auditor = User::factory()->create()->assignRole('Auditor');
        $this->actingAs($auditor)->get('/people')->assertForbidden();
        Livewire::actingAs($auditor)->test(Workspace::class, ['section' => 'movements'])
            ->set('name', 'Intruso')->set('number', '123')->call('savePerson')->assertForbidden();
        $this->assertDatabaseCount('people', 0);
    }

    public function test_operator_cannot_export_or_manage_users(): void
    {
        $operator = User::factory()->create()->assignRole('Operador');
        $this->actingAs($operator)->get('/users')->assertForbidden();
        $this->get('/reports/movements.csv?from=2026-10-01&to=2026-10-15')->assertForbidden();
    }

    public function test_administrator_can_create_search_edit_and_delete_companies(): void
    {
        $admin = User::factory()->create()->assignRole('Administrador');
        $this->actingAs($admin)->get('/companies')->assertOk()->assertSee('Añadir empresa');
        Company::create(['name' => 'Almacenes Unidos', 'short_name' => 'AU', 'location' => 'Puebla']);

        $component = Livewire::actingAs($admin)->test(Workspace::class, ['section' => 'companies'])
            ->call('createCompany')
            ->set('name', '   ')
            ->call('saveCompany')->assertHasErrors(['name', 'companyShortName'])->assertHasNoErrors('location')
            ->set('name', ' Corporativo del Pacífico ')->set('companyShortName', 'CDP')->set('location', '  ')
            ->call('saveCompany')->assertHasNoErrors()->assertSet('showCompanyModal', false)->assertSee('—');

        $company = Company::where('short_name', 'CDP')->firstOrFail();
        $this->assertSame(['Corporativo del Pacífico', null], [$company->name, $company->location]);
        $component->call('editCompany', $company->id)->assertSet('location', '')
            ->set('location', 'Guadalajara')->call('saveCompany')->assertHasNoErrors();
        foreach (['Pacífico', 'CDP', 'Guadalajara'] as $term) {
            $component->set('search', $term)->assertSee('Corporativo del Pacífico')->assertDontSee('Almacenes Unidos');
        }

        $component->set('search', '')
            ->call('editCompany', $company->id)->assertSet('companyShortName', 'CDP')->assertSet('location', 'Guadalajara')
            ->set('location', 'Zapopan')->call('saveCompany')->assertHasNoErrors()->assertSee('Zapopan')
            ->call('deleteCompany', $company->id)->assertDontSee('Corporativo del Pacífico');

        $this->assertModelMissing($company);
        $events = Activity::forSubject($company)->oldest('id')->get();
        $this->assertSame(['created', 'updated', 'updated', 'deleted'], $events->pluck('description')->all());
        $this->assertNull($events[1]->getProperty('before.location'));
        $this->assertSame('Guadalajara', $events[2]->getProperty('before.location'));
        $this->assertSame('Zapopan', $events[3]->getProperty('before.location'));
        $this->get('/audit-companies')->assertOk()->assertSee('Corporativo del Pacífico')->assertSee('>Baja<', false);
    }

    public function test_auditor_can_view_company_history_but_cannot_modify_the_catalog(): void
    {
        $company = Company::create(['name' => 'Empresa local', 'short_name' => 'EL', 'location' => 'Mérida']);
        $this->assignRoleToCompany('Auditor', $company);
        $auditor = User::factory()->create()->assignRole('Auditor');
        $this->actingAs($auditor)->get('/audit-companies')->assertOk()->assertSee('Empresa local');
        $this->get('/companies')->assertForbidden();
        Livewire::actingAs($auditor)->test(Workspace::class, ['section' => 'audit-companies'])
            ->call('saveCompany')->assertForbidden();
        Livewire::actingAs($auditor)->test(Workspace::class, ['section' => 'audit-companies'])
            ->call('deleteCompany', $company->id)->assertForbidden();
        $this->assertModelExists($company);
    }

    public function test_company_addresses_and_coordinates_open_the_matching_google_maps_search(): void
    {
        $admin = User::factory()->create()->assignRole('Administrador');
        Company::create(['name' => 'Sucursal Norte', 'short_name' => 'Norte', 'location' => 'Av. México #10, Centro & Norte']);
        Company::create(['name' => 'Sucursal Centro', 'short_name' => 'Centro', 'location' => '19.4326, -99.1332']);

        $this->actingAs($admin)->get('/companies')->assertOk()
            ->assertSee('Av. México #10, Centro & Norte')
            ->assertSeeHtml('href="https://www.google.com/maps/search/?api=1&amp;query=Av.%20M%C3%A9xico%20%2310%2C%20Centro%20%26%20Norte"')
            ->assertSeeHtml('href="https://www.google.com/maps/search/?api=1&amp;query=19.4326%2C-99.1332"')
            ->assertSee('Ver en Google Maps');
    }

    public function test_company_location_accepts_google_maps_links_but_rejects_other_urls_and_invalid_coordinates(): void
    {
        $admin = User::factory()->create()->assignRole('Administrador');
        $shortLink = 'https://maps.app.goo.gl/Example123';
        $longLink = 'https://www.google.com/maps/place/Example/data='.str_repeat('!1m2', 80);

        $component = Livewire::actingAs($admin)->test(Workspace::class, ['section' => 'companies'])
            ->call('createCompany')
            ->set('name', 'Sucursal de prueba')->set('companyShortName', 'Prueba')
            ->set('location', 'https://example.test/maps')->call('saveCompany')->assertHasErrors('location')
            ->set('location', '91, -99')->call('saveCompany')->assertHasErrors('location');
        $this->assertDatabaseCount('companies', 0);

        $component->set('location', $shortLink)->call('saveCompany')->assertHasNoErrors();
        $company = Company::firstOrFail();
        $this->assertSame($shortLink, $company->location);
        $this->get('/companies')->assertSeeHtml('href="'.$shortLink.'"');

        $component->call('editCompany', $company->id)->set('location', $longLink)
            ->call('saveCompany')->assertHasNoErrors();
        $this->assertSame($longLink, $company->fresh()->location);
        $this->get('/companies')->assertSeeHtml('href="'.$longLink.'"');
    }

    public function test_login_and_logout_are_audited_without_passwords(): void
    {
        $user = User::factory()->create(['password' => 'a-secure-password'])->assignRole('Administrador');
        $this->post('/login', ['email' => $user->email, 'password' => 'a-secure-password'])->assertRedirect('/vehicle-events');
        $this->assertAuthenticatedAs($user);
        $this->post('/logout')->assertRedirect('/login');
        $this->assertGuest();
        $this->assertSame(2, Activity::whereIn('description', ['auth.login', 'auth.logout'])->count());
        $this->assertStringNotContainsString('a-secure-password', Activity::all()->toJson());
    }

    public function test_login_is_rate_limited(): void
    {
        for ($i = 0; $i < 6; $i++) {
            $this->post('/login', ['email' => 'wrong@example.com', 'password' => 'incorrect'])->assertSessionHasErrors('email');
        }
        $this->assertSame(5, Activity::where('description', 'auth.failed')->count());
    }

    public function test_audit_menu_and_views_require_audit_permission(): void
    {
        $auditor = User::factory()->create()->assignRole('Auditor');
        $response = $this->actingAs($auditor)->get('/audit-logins')->assertOk()
            ->assertSeeInOrder(['Auditorías', 'Todas las operaciones', 'Inicios de sesión', 'Tarjetas RFID', 'Roles']);
        $this->assertMatchesRegularExpression('~href="[^"]*/audit-logins"\s+class="selected"\s+aria-current="page"~', $response->getContent());
        $this->get('/audit-roles')->assertOk();
        $this->get('/audit-devices')->assertOk();

        $operator = User::factory()->create()->assignRole('Operador');
        $this->actingAs($operator)->get('/vehicle-events')->assertOk()->assertDontSee('Auditorías');
        $this->get('/audit')->assertForbidden();
        $this->get('/audit-logins')->assertForbidden();
        $this->get('/audit-people')->assertForbidden();
        $this->get('/audit-roles')->assertForbidden();
    }

    public function test_login_and_catalog_audits_show_only_their_own_history(): void
    {
        $company = Company::create(['name' => 'Empresa de auditoría', 'short_name' => 'EA']);
        $this->assignRoleToCompany('Auditor', $company);
        $auditor = User::factory()->create()->assignRole('Auditor');
        $person = Person::create(['name' => 'Persona archivada', 'employee_number' => 'P-100', 'active' => true, 'company_id' => $company->id]);
        $person->update(['active' => false]);
        $person->update(['active' => true]);
        $group = Group::create(['name' => 'Organización de prueba', 'source' => 'interfaceh', 'external_id' => 54]);
        $person->update(['group_id' => $group->id]);
        User::factory()->create(['email' => 'failed-login@example.com'])->assignRole('Auditor');
        Audit::record('auth.login', $auditor);
        Audit::record('auth.logout', $auditor);
        Audit::record('auth.failed', properties: ['email' => 'failed-login@example.com']);
        Audit::record('backup.requested');

        $this->actingAs($auditor)->get('/audit-logins')->assertOk()
            ->assertSee('auth.login')->assertSee('auth.logout')->assertSee('Intento fallido')
            ->assertSee('failed-login@example.com')->assertDontSee('Persona archivada')->assertDontSee('backup.requested');
        $this->get('/audit-people')->assertOk()
            ->assertSee('Persona archivada')->assertSee('>Alta<', false)->assertSee('>Baja<', false)->assertSee('>Reactivación<', false)
            ->assertDontSee('Organización de prueba')->assertDontSee('failed-login@example.com');
        $this->get('/audit-groups')->assertOk()
            ->assertSee('Organización de prueba')->assertDontSee('Persona archivada');
        $this->get('/audit-users')->assertOk()->assertDontSee('auth.login')->assertDontSee('auth.logout');
        $this->get('/audit')->assertOk()
            ->assertDontSee('backup.requested')->assertSee('failed-login@example.com')->assertSee('Persona archivada');
    }

    public function test_role_audit_reuses_user_history_but_excludes_edits_without_role_changes(): void
    {
        $company = Company::create(['name' => 'Empresa de roles', 'short_name' => 'ER']);
        $this->assignRoleToCompany('Auditor', $company);
        $auditor = User::factory()->create()->assignRole('Auditor');
        Audit::record('user.saved', $auditor, ['before' => null, 'after' => ['role' => 'Auditor', 'name' => 'Alta de rol']]);
        Audit::record('user.saved', $auditor, [
            'before' => ['roles' => ['Operador']],
            'after' => ['role' => 'Auditor', 'name' => 'Cambio de permisos'],
        ]);
        Audit::record('user.saved', $auditor, [
            'before' => ['roles' => ['Auditor']],
            'after' => ['role' => 'Auditor', 'name' => 'Solo cambia el nombre'],
        ]);

        $this->actingAs($auditor)->get('/audit-roles')->assertOk()
            ->assertSee('Asignación de rol')->assertSee('Alta de rol')
            ->assertSee('Cambio de rol')->assertSee('Cambio de permisos')->assertDontSee('Solo cambia el nombre');
        $this->get('/audit-users')->assertOk()->assertSee('Solo cambia el nombre');
    }

    public function test_only_admins_can_create_roles_with_a_unique_name(): void
    {
        $admin = User::factory()->create()->assignRole('Administrador');

        Livewire::actingAs($admin)->test(Workspace::class, ['section' => 'users'])
            ->call('createRole')
            ->set('roleName', 'Operador')->call('saveRole')->assertHasErrors('roleName')
            ->set('roleName', ' Vigilante ')->set('rolePermissions', ['movements.view'])
            ->call('saveRole')->assertHasNoErrors()->assertSet('showRoleEditor', false);

        $this->assertTrue(Role::findByName('Vigilante', 'web')->hasPermissionTo('movements.view'));

        $editor = User::factory()->create()->givePermissionTo('roles.edit', 'roles.view');
        Livewire::actingAs($editor)->test(Workspace::class, ['section' => 'users'])
            ->call('createRole')->assertForbidden();
    }

    public function test_admin_can_edit_role_permissions_and_company_data_is_isolated(): void
    {
        $admin = User::factory()->create()->assignRole('Administrador');
        $alpha = Company::create(['name' => 'Empresa Alfa', 'short_name' => 'AL']);
        $beta = Company::create(['name' => 'Empresa Beta', 'short_name' => 'BE']);
        $operatorRole = Role::findByName('Operador', 'web');

        Livewire::actingAs($admin)->test(Workspace::class, ['section' => 'users'])
            ->call('editRole', $operatorRole->id)
            ->set('rolePermissions', [...Permissions::LEGACY['people.manage'], ...Permissions::LEGACY['vehicles.manage'], ...Permissions::LEGACY['rfid.manage'], ...Permissions::LEGACY['devices.manage'], ...Permissions::LEGACY['settings.manage'], 'movements.view', 'reports.export', 'audit.view'])
            ->set('roleCompanyIds', [(string) $alpha->id])
            ->call('saveRole')->assertHasNoErrors()->assertSet('showRoleEditor', false);

        $this->assertDatabaseHas('company_role', ['company_id' => $alpha->id, 'role_id' => $operatorRole->id]);
        $this->assertDatabaseMissing('company_role', ['company_id' => $beta->id, 'role_id' => $operatorRole->id]);
        $this->assertTrue($operatorRole->fresh()->hasPermissionTo('devices.edit'));

        $personAlpha = Person::create(['name' => 'Ana Alfa', 'employee_number' => 'A-1', 'company_id' => $alpha->id]);
        Person::create(['name' => 'Bea Beta', 'employee_number' => 'B-1', 'company_id' => $beta->id]);
        Vehicle::create(['plate' => 'ALFA-1', 'ownership' => 'company', 'company_id' => $alpha->id, 'description' => 'Alfa']);
        Vehicle::create(['plate' => 'BETA-1', 'ownership' => 'company', 'company_id' => $beta->id, 'description' => 'Beta']);
        $personalAlpha = Vehicle::create(['plate' => 'PERSONAL-ALFA', 'ownership' => 'personal', 'description' => 'Personal Alfa']);
        $personalBeta = Vehicle::create(['plate' => 'PERSONAL-BETA', 'ownership' => 'personal', 'description' => 'Personal Beta']);
        app(RfidService::class)->assign('ALFA-TAG', $personAlpha->id, $personalAlpha->id, [], $admin);
        app(RfidService::class)->assign('BETA-TAG', Person::where('employee_number', 'B-1')->value('id'), $personalBeta->id, [], $admin);
        Device::create(['name' => 'Acceso Alfa', 'model' => 'Test', 'company_id' => $alpha->id]);
        Device::create(['name' => 'Acceso Beta', 'model' => 'Test', 'company_id' => $beta->id]);

        $operator = User::factory()->create()->assignRole('Operador');
        $this->actingAs($operator)->get('/people')->assertOk()->assertSee('Ana Alfa')->assertDontSee('Bea Beta');
        $this->get('/vehicles')->assertOk()->assertSee('ALFA-1')->assertSee('PERSONAL-ALFA')
            ->assertDontSee('BETA-1')->assertDontSee('PERSONAL-BETA');
        $this->get('/personal-vehicles')->assertOk()->assertSee('PERSONAL-ALFA')
            ->assertDontSee('PERSONAL-BETA')->assertDontSee('ALFA-1');
        $this->get('/company-vehicles')->assertOk()->assertSee('ALFA-1')
            ->assertDontSee('BETA-1')->assertDontSee('PERSONAL-ALFA');
        $this->get('/devices')->assertOk()->assertSee('Acceso Alfa')->assertDontSee('Acceso Beta');
        $this->get('/companies')->assertOk()->assertSee('Empresa Alfa')->assertDontSee('Empresa Beta');
    }

    public function test_rfid_tags_are_company_scoped_and_unassigned_tags_can_be_registered_to_a_company(): void
    {
        $alpha = Company::create(['name' => 'Empresa Alfa', 'short_name' => 'AL']);
        $beta = Company::create(['name' => 'Empresa Beta', 'short_name' => 'BE']);
        $this->assignRoleToCompany('Operador', $alpha);
        RfidTag::create(['number' => '1001', 'company_id' => $alpha->id]);
        RfidTag::create(['number' => '2002', 'company_id' => $beta->id]);
        $person = Person::create(['name' => 'Persona Alfa', 'employee_number' => 'A-1', 'company_id' => $alpha->id]);
        $operator = User::factory()->create()->assignRole('Operador');

        $this->actingAs($operator)->get('/rfid-tags')->assertOk()->assertSee('1001')->assertDontSee('2002');
        Livewire::actingAs($operator)->test(Workspace::class, ['section' => 'rfid-tags'])
            ->call('createRfid')->assertSet('rfidCompanyId', (string) $alpha->id)
            ->set('number', '003003')->call('saveRfid')->assertHasNoErrors();
        $this->assertDatabaseHas('rfid_tags', ['number' => '003003', 'company_id' => $alpha->id]);

        Livewire::actingAs($operator)->test(Workspace::class, ['section' => 'rfid'])
            ->set('number', '2002')->set('personId', (string) $person->id)
            ->call('assign')->assertHasErrors('number');
        $this->assertDatabaseMissing('rfid_assignments', ['rfid_tag_id' => RfidTag::where('number', '2002')->value('id')]);
    }

    public function test_role_without_companies_has_no_company_data_and_developer_account_is_hidden(): void
    {
        $operator = User::factory()->create()->assignRole('Operador');
        Person::create(['name' => 'Persona sin acceso', 'employee_number' => 'X-1']);
        $developer = User::factory()->create([
            'name' => 'Cuenta de desarrollo',
            'email' => config('smartgate.hidden_admin_email'),
        ])->assignRole('Administrador');
        Audit::record('auth.login', $developer);
        Audit::record('auth.failed', properties: ['email' => mb_strtoupper($developer->email)]);

        $this->actingAs($operator)->get('/people')->assertOk()->assertDontSee('Persona sin acceso');
        $admin = User::factory()->create()->assignRole('Administrador');
        $this->actingAs($admin)->get('/users')->assertOk()->assertDontSee('Cuenta de desarrollo')->assertDontSee($developer->email);
        $this->get('/audit')->assertOk()->assertDontSee('Cuenta de desarrollo')->assertDontSee($developer->email);
        Livewire::actingAs($admin)->test(Workspace::class, ['section' => 'users'])
            ->call('editUser', $developer->id)->assertNotFound();

        $this->assertTrue($developer->fresh()->hasRole('Administrador'));
    }

    public function test_users_with_visible_false_are_hidden_without_disabling_their_login(): void
    {
        $admin = User::factory()->create()->assignRole('Administrador');
        $visible = User::factory()->create(['name' => 'Usuario visible'])->assignRole('Auditor');
        $hidden = User::factory()->create([
            'name' => 'Usuario no visible',
            'visible' => false,
            'password' => 'test-login-password',
        ])->assignRole('Auditor');

        $this->assertTrue($visible->fresh()->visible);
        $this->actingAs($admin)->get('/users')->assertOk()
            ->assertSee('Usuario visible')->assertDontSee('Usuario no visible')->assertDontSee($hidden->email);
        Livewire::actingAs($admin)->test(Workspace::class, ['section' => 'users'])
            ->call('editUser', $hidden->id)->assertNotFound();

        $hidden->update(['visible' => true]);
        $this->get('/users')->assertOk()->assertSee('Usuario no visible');
        $hidden->update(['visible' => false]);

        $this->post('/logout')->assertRedirect('/login');
        $this->post('/login', ['email' => $hidden->email, 'password' => 'test-login-password'])
            ->assertRedirect('/vehicle-events');
        $this->assertAuthenticatedAs($hidden);
        $this->assertTrue($hidden->fresh()->hasRole('Auditor'));
    }

    public function test_global_configuration_sections_and_actions_are_admin_only(): void
    {
        $company = Company::create(['name' => 'Empresa Alfa', 'short_name' => 'AL']);
        $role = Role::findByName('Operador', 'web');
        $role->syncPermissions([...Permissions::LEGACY['integrations.manage'], ...Permissions::LEGACY['backups.manage'], ...Permissions::LEGACY['settings.manage'], 'movements.view']);
        DB::table('company_role')->insert(['company_id' => $company->id, 'role_id' => $role->id]);
        $operator = User::factory()->create()->assignRole($role);

        $this->actingAs($operator);
        foreach (['integrations', 'logs-hikcentral', 'interfaceh', 'backups', 'smtp', 'timezone'] as $section) {
            $this->get('/'.$section)->assertForbidden();
        }
        $this->assertArrayNotHasKey('Configuración', Workspace::menuGroupsFor($operator));
        $this->assertArrayNotHasKey('Logs', Workspace::menuGroupsFor($operator));
        Livewire::actingAs($operator)->test(Workspace::class, ['section' => 'summary'])
            ->call('syncHikcentralNow')->assertForbidden();
    }

    public function test_person_and_vehicle_photos_are_company_scoped(): void
    {
        Storage::fake('local');
        $company = Company::create(['name' => 'Empresa visible', 'short_name' => 'EV']);
        $otherCompany = Company::create(['name' => 'Empresa restringida', 'short_name' => 'ER']);
        $this->assignRoleToCompany('Operador', $company);
        Storage::disk('local')->put('people/visible.jpg', 'photo');
        Storage::disk('local')->put('people/restricted.jpg', 'photo');
        Storage::disk('local')->put('vehicles/visible.jpg', 'photo');
        Storage::disk('local')->put('vehicles/restricted.jpg', 'photo');
        $person = Person::create(['name' => 'Visible', 'employee_number' => 'V-1', 'company_id' => $company->id, 'hikcentral_photo_path' => 'people/visible.jpg']);
        $restrictedPerson = Person::create(['name' => 'Restringida', 'employee_number' => 'R-1', 'company_id' => $otherCompany->id, 'hikcentral_photo_path' => 'people/restricted.jpg']);
        $vehicle = Vehicle::create(['plate' => 'VISIBLE-1', 'ownership' => 'company', 'company_id' => $company->id, 'description' => 'Visible', 'photo_path' => 'vehicles/visible.jpg']);
        $restrictedVehicle = Vehicle::create(['plate' => 'RESTRICTED-1', 'ownership' => 'company', 'company_id' => $otherCompany->id, 'description' => 'Restricted', 'photo_path' => 'vehicles/restricted.jpg']);
        $operator = User::factory()->create()->assignRole('Operador');

        $this->actingAs($operator)->get(route('people.photo', $person))->assertOk();
        $this->get(route('people.photo', $restrictedPerson))->assertNotFound();
        $this->get(route('vehicles.photo', $vehicle))->assertOk();
        $this->get(route('vehicles.photo', $restrictedVehicle))->assertNotFound();
    }

    public function test_person_vehicle_user_and_device_forms_persist_and_audit(): void
    {
        $this->mock(ExportHikCentralVehicle::class)->shouldReceive('create')->once()->andReturn('remote-vehicle');
        $admin = User::factory()->create()->assignRole('Administrador');
        $company = Company::create(['name' => 'Empresa de personal', 'short_name' => 'EP']);
        $tag = RfidTag::create(['number' => '000123', 'company_id' => $company->id]);
        Livewire::actingAs($admin)->test(Workspace::class, ['section' => 'people'])
            ->set('name', 'María Pérez')->set('number', '00123')->set('department', 'Operaciones')
            ->call('savePerson')->assertHasNoErrors();
        Livewire::actingAs($admin)->test(Workspace::class, ['section' => 'vehicles'])
            ->set('plate', 'abc-123')->set('vehicleBrand', 'Toyota')->set('vehicleModel', 'Hilux')
            ->set('vehicleVersion', 'SR')->set('vehicleColor', 'Blanco')->set('vehicleOwnership', 'company')
            ->set('vehicleRfidId', (string) $tag->id)
            ->set('vehicleCompanyId', (string) $company->id)->call('saveVehicle')->assertHasNoErrors();
        Livewire::actingAs($admin)->test(Workspace::class, ['section' => 'devices'])
            ->set('name', 'Acceso norte')->set('model', 'DS-K1T341CMFW')->set('baseUrl', 'https://192.0.2.10')
            ->set('username', 'device-user')->set('password', 'device-super-secret')->set('location', 'Norte')
            ->call('saveDevice')->assertHasNoErrors();
        Livewire::actingAs($admin)->test(Workspace::class, ['section' => 'users'])
            ->set('name', 'Auditor Uno')->set('email', 'auditor@example.com')->set('password', 'new-secure-password')
            ->set('role', 'Auditor')->call('saveUser')->assertHasNoErrors();
        $this->assertDatabaseHas('people', ['employee_number' => '00123']);
        $this->assertDatabaseHas('vehicles', ['plate' => 'ABC-123']);
        $this->assertTrue(User::where('email', 'auditor@example.com')->firstOrFail()->hasRole('Auditor'));
        $json = Activity::all()->toJson();
        $this->assertStringNotContainsString('device-super-secret', $json);
        $this->assertStringNotContainsString('new-secure-password', $json);
        $this->assertStringNotContainsString('device-user', $json);
        $this->assertDatabaseHas('devices', ['read_enabled' => false, 'write_enabled' => false]);
    }

    public function test_devices_belong_to_a_company_and_summary_counts_todays_events_per_company(): void
    {
        $admin = User::factory()->create()->assignRole('Administrador');
        $this->assertSame(['summary', 'areas-dashboard', 'people-events', 'vehicle-events', 'movements', 'movements-people', 'movements-vehicles'], Workspace::menuGroupsFor($admin)['Panel']);
        $this->assertContains('areas', Workspace::menuGroupsFor($admin)['Administrativos']);
        $devices = Livewire::actingAs($admin)->test(Workspace::class, ['section' => 'devices'])
            ->set('name', 'Manual')->set('model', 'DS-K1T341CMFW')->set('baseUrl', 'https://192.0.2.10')
            ->set('username', 'u')->set('password', 'p')->set('location', 'Norte')->call('saveDevice')->assertHasNoErrors();
        $manual = Device::sole();
        $this->assertNull($manual->company_id);

        $alpha = Company::create(['name' => 'Alpha', 'short_name' => 'AL']);
        $first = HikCentralDevice::create(['index_code' => '37', 'name' => 'PORTON']);
        $devices->call('addHikcentralDevice', $first->id)->assertHasNoErrors();
        $this->assertSame($alpha->id, $first->fresh()->device->company_id);

        $beta = Company::create(['name' => 'Beta', 'short_name' => 'BE']);
        $second = HikCentralDevice::create(['index_code' => '38', 'name' => 'BODEGA']);
        $devices->call('addHikcentralDevice', $second->id)->assertHasErrors('device');
        $this->assertNull($second->fresh()->device_id);
        $devices->set('pendingCompany.'.$second->id, (string) $beta->id)->call('addHikcentralDevice', $second->id)->assertHasNoErrors();
        $this->assertSame($beta->id, $second->fresh()->device->company_id);
        $devices->call('editDevice', $manual->id)->assertSet('companyId', '')->call('saveDevice')->assertHasErrors('companyId')
            ->set('companyId', (string) $alpha->id)->set('password', 'p')->call('saveDevice')->assertHasNoErrors();
        $this->assertSame($alpha->id, $manual->fresh()->company_id);

        $this->travelTo('2026-12-14 15:00:00');
        $person = Person::create(['employee_number' => '1', 'name' => 'Activa']);
        Person::create(['employee_number' => '2', 'name' => 'Baja', 'active' => false]);
        $vehicle = Vehicle::create(['plate' => 'A-1', 'description' => 'Uno', 'ownership' => 'company', 'company_id' => $alpha->id]);
        $row = ['external_id' => 'x', 'event_type' => '5:1', 'direction' => 'entry', 'location' => 'Caseta', 'received_at' => now(), 'payload' => []];
        Movement::create(['device_id' => $manual->id, 'occurred_at' => now(), 'external_id' => 'a', 'person_id' => $person->id, 'card_number' => '100'] + $row);
        Movement::create(['device_id' => $first->fresh()->device_id, 'occurred_at' => now()->subHour(), 'external_id' => 'b', 'vehicle_id' => $vehicle->id, 'card_number' => '200'] + $row);
        Movement::create(['device_id' => $second->fresh()->device_id, 'occurred_at' => now()->startOfDay()->subSecond(), 'external_id' => 'c'] + $row);
        $alphaEvents = ['people' => ['entry' => 1, 'exit' => 0], 'vehicles' => ['entry' => 1, 'exit' => 0]];
        $emptyEvents = ['people' => ['entry' => 0, 'exit' => 0], 'vehicles' => ['entry' => 0, 'exit' => 0]];

        Livewire::actingAs($admin)->test(Workspace::class, ['section' => 'summary'])
            ->assertViewHas('summary', fn (array $summary) => $summary['events_today'] === $alphaEvents && $summary['date'] === '2026-12-14'
                && array_column($summary['companies'], 'events', 'name') === ['Alpha' => $alphaEvents, 'Beta' => $emptyEvents]
                && array_column($summary['companies'], 'devices', 'name') === ['Alpha' => 2, 'Beta' => 1])
            ->assertSeeInOrder(['Entradas de personas hoy', 'Alpha', 'Beta']);
        $this->actingAs($admin)->get('/summary')->assertOk()->assertSee('Pasos del día por empresa');
    }

    public function test_company_can_be_assigned_to_an_imported_device_without_isapi_configuration(): void
    {
        $admin = User::factory()->create()->assignRole('Administrador');
        $company = Company::create(['name' => 'Alpha', 'short_name' => 'AL']);
        Company::create(['name' => 'Beta', 'short_name' => 'BE']);
        $device = Device::create([
            'source' => 'attendance', 'external_id' => 88, 'name' => 'Lector de personal', 'model' => 'DS-K1T671TM-3XF',
            'ip_address' => '192.0.2.88', 'port' => 8000, 'location' => '',
        ]);

        Livewire::actingAs($admin)->test(Workspace::class, ['section' => 'devices'])
            ->assertDontSee('device-modal-title')
            ->call('editDevice', $device->id)
            ->assertSee('device-modal-title')->assertSee('sin volver a capturar la conexión ISAPI')
            ->set('companyId', (string) $company->id)
            ->call('saveDevice')
            ->assertHasNoErrors()
            ->assertDontSee('device-modal-title');

        $this->assertSame($company->id, $device->fresh()->company_id);
        $this->assertNull($device->fresh()->base_url);
        $this->assertNull($device->fresh()->username);
    }

    public function test_person_modal_create_and_edit_flow(): void
    {
        $admin = User::factory()->create()->assignRole('Administrador');
        $component = Livewire::actingAs($admin)->test(Workspace::class, ['section' => 'people'])
            ->assertDontSee('person-modal-title')
            ->call('createPerson')->assertSet('showPersonModal', true)->assertSee('Añadir persona')
            ->call('savePerson')->assertHasErrors(['name', 'number'])->assertSet('showPersonModal', true)
            ->set('name', 'Ana Ruiz')->set('number', 'E-1')->call('savePerson')
            ->assertHasNoErrors()->assertSet('showPersonModal', false);
        $person = Person::where('employee_number', 'E-1')->firstOrFail();
        $component->call('editPerson', $person->id)->assertSet('showPersonModal', true)->assertSet('name', 'Ana Ruiz')
            ->set('name', 'Ana Ruiz Gómez')->call('savePerson')->assertSet('showPersonModal', false);
        $this->assertSame('Ana Ruiz Gómez', $person->fresh()->name);
        $component->call('createPerson')->call('closePersonModal')->assertSet('showPersonModal', false)->assertSet('name', '');
    }

    public function test_vehicle_modal_create_and_edit_flow(): void
    {
        $this->mock(ExportHikCentralVehicle::class)->shouldReceive('create')->once()->andReturn('remote-vehicle');
        Storage::fake('local');
        $admin = User::factory()->create()->assignRole('Administrador');
        $company = Company::create(['name' => 'Empresa de vehículos', 'short_name' => 'EV']);
        $tag = RfidTag::create(['number' => '000123', 'company_id' => $company->id]);
        $component = Livewire::actingAs($admin)->test(Workspace::class, ['section' => 'vehicles'])
            ->assertDontSee('vehicle-modal-title')
            ->call('createVehicle')->assertSet('showVehicleModal', true)->assertSee('Añadir vehículo')
            ->call('saveVehicle')->assertHasErrors(['plate', 'vehicleBrand', 'vehicleModel', 'vehicleVersion', 'vehicleColor', 'vehicleOwnership'])->assertSet('showVehicleModal', true)
            ->set('plate', 'abc-123')->set('vehicleBrand', 'Toyota')->set('vehicleModel', 'Hilux')
            ->set('vehicleVersion', 'SR')->set('vehicleColor', 'Blanco')->set('vehicleOwnership', 'personal')
            ->set('vehicleRfidId', (string) $tag->id)->call('saveVehicle')
            ->assertHasNoErrors()->assertSet('showVehicleModal', false)->assertSee('default-vehicle.svg');
        $vehicle = Vehicle::where('plate', 'ABC-123')->firstOrFail();
        $this->assertNull($vehicle->photo_path);
        $this->assertSame('Toyota · Hilux · SR · Blanco', $vehicle->description);
        $this->assertSame('personal', $vehicle->ownership);
        $this->assertNull($vehicle->economic_number);
        $this->assertNull($vehicle->year);
        $component->call('editVehicle', $vehicle->id)->assertSet('showVehicleModal', true)->assertSet('plate', 'ABC-123')->assertSet('vehicleOwnership', 'personal')
            ->set('vehicleOwnership', 'invalid')->call('saveVehicle')->assertHasErrors(['vehicleOwnership'])
            ->set('vehicleOwnership', 'company')
            ->set('vehicleCompanyId', (string) $company->id)
            ->set('vehicleYear', '999')->call('saveVehicle')->assertHasErrors(['vehicleYear'])
            ->set('vehicleEconomicNumber', '  00042  ')->set('vehicleYear', '2024')
            ->set('vehicleColor', 'Gris')->set('vehiclePhoto', UploadedFile::fake()->image('vehicle.jpg'))
            ->call('saveVehicle')->assertHasNoErrors()->assertSet('showVehicleModal', false)
            ->assertSeeHtml('<td>00042</td>')->assertSeeHtml('<td>2024</td>');
        $vehicle->refresh();
        $this->assertSame('Gris', $vehicle->color);
        $this->assertSame('company', $vehicle->ownership);
        $this->assertSame('00042', $vehicle->economic_number);
        $this->assertEquals(2024, $vehicle->year);
        $this->assertNotNull($vehicle->photo_path);
        Storage::disk('local')->assertExists($vehicle->photo_path);
        $component->call('editVehicle', $vehicle->id)
            ->assertSet('vehicleEconomicNumber', '00042')->assertSet('vehicleYear', '2024')
            ->set('vehicleEconomicNumber', '')->set('vehicleYear', '')->call('saveVehicle')->assertHasNoErrors();
        $this->assertNull($vehicle->fresh()->economic_number);
        $this->assertNull($vehicle->fresh()->year);
        $component->call('createVehicle')->call('closeVehicleModal')->assertSet('showVehicleModal', false)->assertSet('plate', '');
        $this->actingAs($admin)->get(route('vehicles.photo', $vehicle))->assertOk()->assertHeader('content-type', 'image/jpeg');
        $auditor = User::factory()->create()->assignRole('Auditor');
        $this->actingAs($auditor)->get(route('vehicles.photo', $vehicle))->assertForbidden();
    }

    public function test_vehicle_optional_details_are_saved_on_creation_from_a_filtered_list(): void
    {
        $this->mock(ExportHikCentralVehicle::class)->shouldReceive('create')->once()->andReturn('remote-vehicle');
        $admin = User::factory()->create()->assignRole('Administrador');
        $company = Company::create(['name' => 'Empresa de vehículos', 'short_name' => 'EV']);
        $tag = RfidTag::create(['number' => '000123', 'company_id' => $company->id]);

        Livewire::actingAs($admin)->test(Workspace::class, ['section' => 'company-vehicles'])
            ->call('createVehicle')
            ->assertViewHas('vehicleRfidTags', fn ($tags) => $tags->contains($tag))
            ->set('plate', 'EMP-123')->set('vehicleBrand', 'Ford')->set('vehicleModel', 'F150')
            ->set('vehicleVersion', 'XL')->set('vehicleColor', 'Blanco')->set('vehicleOwnership', 'company')
            ->set('vehicleCompanyId', (string) $company->id)->set('vehicleRfidId', (string) $tag->id)
            ->set('vehicleEconomicNumber', 'A-001')->set('vehicleYear', '2025')
            ->call('saveVehicle')->assertHasNoErrors()->assertSeeHtml('<td>A-001</td>')->assertSeeHtml('<td>2025</td>');

        $this->assertDatabaseHas('vehicles', ['plate' => 'EMP-123', 'economic_number' => 'A-001', 'year' => 2025]);
    }

    private function assignRoleToCompany(string $roleName, Company $company): void
    {
        DB::table('company_role')->insert([
            'role_id' => Role::findByName($roleName, 'web')->id,
            'company_id' => $company->id,
        ]);
    }
}
