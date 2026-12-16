<?php

namespace Tests\Feature;

use App\Livewire\Workspace;
use App\Models\User;
use App\Support\Audit;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class FirstLoginPasswordTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    private function createSa(): User
    {
        $user = User::factory()->create(['name' => 'sa', 'email' => 'sa', 'password' => 'initial-password']);
        $user->forceFill(['must_change_password' => true])->save();
        $user->assignRole('Administrador');

        return $user;
    }

    public function test_sa_login_requires_password_change_and_blocks_other_web_endpoints(): void
    {
        $user = $this->createSa();
        $this->post('/login', ['email' => 'sa', 'password' => 'initial-password'])
            ->assertRedirect(route('password.change'));
        $this->assertAuthenticatedAs($user);

        foreach (['/vehicle-events', '/users', '/reports/movements.csv', '/vehicles/1/photo'] as $path) {
            $this->get($path)->assertRedirect(route('password.change'));
        }
        $this->post(Livewire::getUpdateUri(), [])->assertRedirect(route('password.change'));
        $this->get('/password/change')->assertOk()->assertSee('Cambiar contraseña')->assertDontSee('Menú principal');
        $this->post('/logout')->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_password_change_validates_current_password_confirmation_and_strength(): void
    {
        $user = $this->createSa();
        $this->actingAs($user);
        $this->post('/password/change', [
            'current_password' => 'wrong', 'password' => 'short', 'password_confirmation' => 'mismatch',
        ])->assertSessionHasErrors(['current_password', 'password']);
        $this->post('/password/change', [
            'current_password' => 'initial-password',
            'password' => 'initial-password',
            'password_confirmation' => 'initial-password',
        ])->assertSessionHasErrors('password');
        $this->assertTrue($user->fresh()->must_change_password);
        $this->assertTrue(Hash::check('initial-password', $user->fresh()->password));
    }

    public function test_password_change_unlocks_access_and_old_password_no_longer_works(): void
    {
        $user = $this->createSa();
        $this->actingAs($user)->post('/password/change', [
            'current_password' => 'initial-password',
            'password' => 'new-secure-password',
            'password_confirmation' => 'new-secure-password',
        ])->assertRedirect('/vehicle-events');
        $this->assertFalse($user->fresh()->must_change_password);
        $this->assertTrue(Hash::check('new-secure-password', $user->fresh()->password));
        $this->assertFalse(Hash::check('initial-password', $user->fresh()->password));
        $this->get('/users')->assertOk();
        $this->post('/logout');
        $this->post('/login', ['email' => 'sa', 'password' => 'initial-password'])->assertSessionHasErrors('email');
        $this->post('/login', ['email' => 'sa', 'password' => 'new-secure-password'])->assertRedirect('/vehicle-events');
        $this->assertStringNotContainsString('new-secure-password', Activity::all()->toJson());
    }

    public function test_sa_is_hidden_from_users_and_audits_without_deleting_history(): void
    {
        $sa = $this->createSa();
        Audit::record('admin.created', $sa);
        Audit::record('auth.failed', properties: ['email' => 'sa']);
        $count = Activity::count();
        $admin = User::factory()->create()->assignRole('Administrador');

        Livewire::actingAs($admin)->test(Workspace::class, ['section' => 'users'])
            ->assertViewHas('rows', fn ($rows) => ! $rows->contains('id', $sa->id))
            ->call('editUser', $sa->id)->assertNotFound();
        $this->actingAs($admin)->get('/audit')->assertOk()->assertDontSee('admin.created');
        $this->assertDatabaseCount('activity_log', $count);
        $this->assertTrue($sa->fresh()->hasRole('Administrador'));
    }

    public function test_normal_users_keep_their_existing_login_flow(): void
    {
        $user = User::factory()->create(['password' => 'normal-password'])->assignRole('Auditor');
        $this->post('/login', ['email' => $user->email, 'password' => 'normal-password'])
            ->assertRedirect('/vehicle-events');
        $this->assertAuthenticatedAs($user);
        $this->get('/vehicle-events')->assertOk();
        $this->get('/password/change')->assertOk();
        $this->post('/logout');
        $this->get('/password/change')->assertRedirect('/login');
    }
}
