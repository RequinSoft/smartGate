<?php

namespace Tests\Feature;

use App\Livewire\Workspace;
use App\Models\Movement;
use App\Models\User;
use App\Services\MovementQuery;
use App\Support\Settings;
use Carbon\CarbonImmutable;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class SettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        Settings::flush();
    }

    public function test_configuration_menu_includes_hikcentral_and_interfaceh(): void
    {
        $admin = User::factory()->create()->assignRole('Administrador');

        $this->actingAs($admin)->get('/vehicle-events')->assertOk()
            ->assertSeeInOrder(['Administrativos', 'Dispositivos', 'Configuración', 'Respaldos', 'Correo SMTP', 'Zona horaria', 'HikCentral', 'API interfazH']);
        $this->get('/smtp')->assertOk();
        $this->actingAs($admin)->get('/timezone')->assertOk();
    }

    public function test_menu_shows_server_clock_in_configured_timezone(): void
    {
        Settings::put(['timezone' => 'America/Mexico_City']);
        $this->travelTo(CarbonImmutable::parse('2026-12-14 22:05:09', 'UTC'));

        $this->actingAs(User::factory()->create()->assignRole('Operador'))->get('/vehicle-events')->assertOk()
            ->assertSee('data-timezone="America/Mexico_City"', false)
            ->assertSee('data-now="'.now()->getTimestampMs().'"', false)
            ->assertSeeInOrder(['Hora del servidor', '16:05:09', '2026-12-14', 'America/Mexico_City']);
    }

    public function test_operators_cannot_manage_settings(): void
    {
        $operator = User::factory()->create()->assignRole('Operador');

        $this->actingAs($operator)->get('/smtp')->assertForbidden();
        $this->actingAs($operator)->get('/timezone')->assertForbidden();
    }

    public function test_smtp_settings_are_saved_with_encrypted_password_and_applied(): void
    {
        $admin = User::factory()->create()->assignRole('Administrador');

        Livewire::actingAs($admin)->test(Workspace::class, ['section' => 'smtp'])
            ->set('smtpHost', 'smtp.example.com')->set('smtpPort', '465')->set('smtpScheme', 'smtps')
            ->set('smtpUsername', 'mailer')->set('smtpPassword', 'smtp-super-secret')
            ->set('smtpFromAddress', 'noreply@example.com')->set('smtpFromName', 'SmartGate')
            ->call('saveSmtp')->assertHasNoErrors()->assertSet('smtpPassword', '')->assertSet('smtpPasswordSet', true);

        $stored = DB::table('settings')->where('key', 'smtp_password')->value('value');
        $this->assertNotSame('smtp-super-secret', $stored);
        $this->assertSame('smtp-super-secret', Crypt::decryptString($stored));
        $this->assertSame('smtp', config('mail.default'));
        $this->assertSame('smtp.example.com', config('mail.mailers.smtp.host'));
        $this->assertSame(465, config('mail.mailers.smtp.port'));
        $this->assertSame('noreply@example.com', config('mail.from.address'));
        $this->assertStringNotContainsString('smtp-super-secret', DB::table('activity_log')->get()->toJson());

        Livewire::actingAs($admin)->test(Workspace::class, ['section' => 'smtp'])
            ->set('smtpFromName', 'Otro nombre')->call('saveSmtp')->assertHasNoErrors();
        $this->assertSame($stored, DB::table('settings')->where('key', 'smtp_password')->value('value'));
    }

    public function test_hikcentral_settings_encrypt_credentials_and_preserve_blank_fields(): void
    {
        config(['hikvision.hikcentral' => [
            'url' => null, 'key' => null, 'secret' => null, 'ca_bundle' => null,
            'people_path' => '/api/resource/v1/person/personList',
        ]]);
        $admin = User::factory()->create()->assignRole('Administrador');

        $component = Livewire::actingAs($admin)->test(Workspace::class, ['section' => 'integrations'])
            ->assertSee('Configuración de HikCentral')
            ->set('hikcentralUrl', 'https://hikcentral.example:443/')
            ->set('hikcentralKey', 'private-app-key')->set('hikcentralSecret', 'private-app-secret')
            ->call('saveHikcentral')->assertHasNoErrors()
            ->assertSet('hikcentralKey', '')->assertSet('hikcentralSecret', '')
            ->assertSet('hikcentralKeySet', true)->assertSet('hikcentralSecretSet', true);

        foreach (['key' => 'private-app-key', 'secret' => 'private-app-secret'] as $field => $value) {
            $stored = DB::table('settings')->where('key', 'hikcentral_'.$field)->value('value');
            $this->assertNotSame($value, $stored);
            $this->assertSame($value, Crypt::decryptString($stored));
            $this->assertStringNotContainsString($value, DB::table('activity_log')->get()->toJson());
        }
        $component->set('hikcentralUrl', 'https://other.example')->call('saveHikcentral')->assertHasNoErrors();
        $config = Settings::hikcentral();
        $this->assertSame('https://other.example', $config['url']);
        $this->assertSame('private-app-key', $config['key']);
        $this->assertSame('private-app-secret', $config['secret']);
        Livewire::actingAs($admin)->test(Workspace::class, ['section' => 'integrations'])
            ->assertSet('hikcentralUrl', 'https://other.example')
            ->assertSet('hikcentralKey', '')->assertSet('hikcentralSecret', '')
            ->assertDontSee('private-app-key')->assertDontSee('private-app-secret');
    }

    public function test_hikcentral_form_uses_environment_defaults_without_exposing_them(): void
    {
        config([
            'hikvision.hikcentral.url' => 'https://legacy.example',
            'hikvision.hikcentral.key' => 'legacy-key',
            'hikvision.hikcentral.secret' => 'legacy-secret',
            'hikvision.hikcentral.ca_bundle' => __FILE__,
        ]);
        $admin = User::factory()->create()->assignRole('Administrador');
        Livewire::actingAs($admin)->test(Workspace::class, ['section' => 'integrations'])
            ->assertSet('hikcentralUrl', 'https://legacy.example')
            ->assertSet('hikcentralCaBundle', __FILE__)
            ->assertSet('hikcentralKey', '')->assertSet('hikcentralSecret', '')
            ->assertSet('hikcentralKeySet', true)->assertSet('hikcentralSecretSet', true)
            ->set('hikcentralCaBundle', '')->call('saveHikcentral')->assertHasNoErrors()
            ->assertDontSee('legacy-key')->assertDontSee('legacy-secret');

        $config = Settings::hikcentral();
        $this->assertSame('legacy-key', $config['key']);
        $this->assertSame('legacy-secret', $config['secret']);
        $this->assertNull($config['ca_bundle']);
    }

    public function test_hikcentral_settings_validate_credentials_origin_and_ca_file(): void
    {
        config(['hikvision.hikcentral.key' => null, 'hikvision.hikcentral.secret' => null]);
        $admin = User::factory()->create()->assignRole('Administrador');
        $component = Livewire::actingAs($admin)->test(Workspace::class, ['section' => 'integrations'])
            ->set('hikcentralUrl', 'https://hikcentral.example')->call('saveHikcentral')
            ->assertHasErrors(['hikcentralKey', 'hikcentralSecret'])
            ->set('hikcentralKey', "key\ninjected-header")->set('hikcentralSecret', 'secret')
            ->call('saveHikcentral')->assertHasErrors('hikcentralKey')
            ->set('hikcentralKey', 'key');

        foreach (['http://hikcentral.example', 'https://user:password@hikcentral.example',
            'https://hikcentral.example/artemis', 'https://hikcentral.example?token=value',
            'https://hikcentral.example#fragment'] as $url) {
            $component->set('hikcentralUrl', $url)->call('saveHikcentral')->assertHasErrors('hikcentralUrl');
        }
        $component->set('hikcentralUrl', 'https://hikcentral.example')
            ->set('hikcentralCaBundle', '/nonexistent-smartgate-ca.pem')->call('saveHikcentral')
            ->assertHasErrors('hikcentralCaBundle');
        $this->assertDatabaseMissing('settings', ['key' => 'hikcentral_url']);
        $component->set('hikcentralCaBundle', __FILE__)->call('saveHikcentral')->assertHasNoErrors();
        $this->assertSame(__FILE__, Settings::hikcentral()['ca_bundle']);
    }

    public function test_hikcentral_configuration_is_exclusive_to_administrators(): void
    {
        $operator = User::factory()->create()->assignRole('Operador');
        $this->actingAs($operator)->get('/integrations')->assertForbidden();
        Livewire::actingAs($operator)->test(Workspace::class, ['section' => 'vehicle-events'])
            ->call('saveHikcentral')->assertForbidden();

        $importer = User::factory()->create()->givePermissionTo(['integrations.configure', 'settings.integration', 'movements.view']);
        $this->actingAs($importer)->get('/integrations')->assertForbidden();
        Livewire::actingAs($importer)->test(Workspace::class, ['section' => 'vehicle-events'])
            ->call('saveHikcentral')->assertForbidden();
        $this->assertDatabaseMissing('settings', ['key' => 'hikcentral_url']);
    }

    public function test_timezone_is_validated_and_used_for_display_and_day_filters(): void
    {
        $admin = User::factory()->create()->assignRole('Administrador');

        Livewire::actingAs($admin)->test(Workspace::class, ['section' => 'timezone'])
            ->set('timezone', 'Mars/Olympus')->call('saveTimezone')->assertHasErrors('timezone')
            ->set('timezone', 'America/Mexico_City')->call('saveTimezone')->assertHasNoErrors();

        $this->assertSame('America/Mexico_City', Settings::timezone());
        $this->assertSame('America/Mexico_City', config('app.schedule_timezone'));
        $this->assertSame('2026-01-01 18:00:00', Settings::local('2026-01-02 00:00:00'));

        $sql = MovementQuery::build(['from' => '2026-01-01', 'to' => '2026-01-01']);
        $bindings = array_map(fn ($value) => $value instanceof \DateTimeInterface ? $value->format('Y-m-d H:i:s') : $value, $sql->getBindings());
        $this->assertSame(['2026-01-01 06:00:00', '2026-01-02 06:00:00'], $bindings);
        $this->assertInstanceOf(Movement::class, $sql->getModel());
    }
}
