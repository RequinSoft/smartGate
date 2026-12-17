<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_installation_seeder_is_repeatable_and_grants_all_expected_permissions(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->seed(DatabaseSeeder::class);
        $this->assertDatabaseCount('permissions', 11);
        $this->assertDatabaseCount('roles', 3);
        $this->assertDatabaseCount('users', 0);
        $this->assertCount(11, Role::findByName('Administrador')->permissions);
        $this->assertCount(3, Role::findByName('Auditor')->permissions);
    }

    public function test_admin_command_creates_the_first_visible_account_with_all_permissions(): void
    {
        $this->artisan('smartgate:admin', ['email' => 'first@example.test', '--name' => 'Primer administrador'])
            ->expectsQuestion('Contraseña del administrador (mínimo 12 caracteres)', 'test-admin-password')
            ->expectsOutput('Administrador creado sin contraseña predeterminada.')
            ->assertExitCode(0);

        $user = User::where('email', 'first@example.test')->sole();
        $this->assertSame('Primer administrador', $user->name);
        $this->assertTrue($user->visible);
        $this->assertTrue(Hash::check('test-admin-password', $user->password));
        $this->assertTrue($user->hasRole('Administrador'));
        $this->assertCount(11, $user->getAllPermissions());
        $this->assertDatabaseHas('activity_log', ['description' => 'admin.created', 'subject_id' => $user->id]);
    }

    public function test_creating_another_admin_preserves_existing_accounts_and_role_permissions(): void
    {
        $this->seed(RoleSeeder::class);
        $existing = User::factory()->create()->assignRole('Administrador');
        $previousPassword = $existing->password;
        $operator = Role::findByName('Operador');
        $operator->syncPermissions(['movements.view']);

        $this->artisan('smartgate:admin', ['email' => 'another@example.test'])
            ->expectsQuestion('Contraseña del administrador (mínimo 12 caracteres)', 'test-admin-password')
            ->assertExitCode(0);

        $this->assertSame($previousPassword, $existing->fresh()->password);
        $this->assertSame(['movements.view'], $operator->fresh()->permissions->pluck('name')->all());
        $this->assertDatabaseCount('users', 2);
    }
}
