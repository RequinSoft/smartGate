<?php

namespace Tests\Feature;

use App\Http\Controllers\HikCentralEventController;
use App\Livewire\CameraManager;
use App\Models\Camera;
use App\Models\Device;
use App\Models\DeviceReader;
use App\Models\EventSnapshot;
use App\Models\Movement;
use App\Models\User;
use App\Services\EventSnapshots;
use App\Support\Settings;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class CameraTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Device $device;

    protected function setUp(): void
    {
        parent::setUp();
        Settings::flush();
        $this->seed(RoleSeeder::class);
        Storage::fake('local');
        $this->admin = User::factory()->create()->assignRole('Administrador');
        $this->device = Device::create(['name' => 'Portón', 'model' => 'DS-K2814', 'direction' => 'unknown']);
        DeviceReader::create(['device_id' => $this->device->id, 'external_id' => '9', 'door_index_code' => '56', 'door_name' => 'Puerta 3', 'direction' => 'entry']);
    }

    public function test_camera_is_linked_to_doors_and_keeps_its_password_until_the_address_changes(): void
    {
        $component = Livewire::actingAs($this->admin)->test(CameraManager::class)
            ->call('create')
            ->set('name', 'Carril')->set('brand', 'axis')->set('baseUrl', 'http://10.0.0.5/')
            ->set('username', 'root')->set('password', 'secreta')
            ->call('save')->assertHasErrors('doors')
            ->set('doors', ['56'])->call('save')->assertHasNoErrors();

        $camera = Camera::sole();
        $this->assertSame('secreta', $camera->password);
        $this->assertSame('http://10.0.0.5/axis-cgi/jpg/image.cgi?camera=1', $camera->snapshotUrl());
        $this->assertSame(['56'], $camera->doors()->pluck('door_index_code')->all());

        $component->call('edit', $camera->id)->set('baseUrl', 'http://10.0.0.9')->call('save')->assertHasErrors('password');
    }

    public function test_notification_takes_a_photo_that_is_attached_to_the_synchronized_event(): void
    {
        $camera = $this->camera();
        Http::fake(['*' => Http::response("\xFF\xD8\xFFfoto")]);
        $time = now()->startOfSecond();
        $url = $this->webhookUrl();
        $payload = ['method' => 'OnEventNotify', 'params' => ['events' => [
            ['srcIndex' => '56', 'eventType' => 198914, 'happenTime' => $time->toIso8601String(), 'data' => ['ExtEventCardNo' => '7001']],
        ]]];

        $this->postJson('/api/hikcentral/events/incorrecto', $payload)->assertNotFound();
        $this->postJson($url, $payload)->assertOk();
        $this->postJson($url, $payload)->assertOk();

        $snapshot = EventSnapshot::sole();
        Storage::disk('local')->assertExists($snapshot->path);
        Http::assertSentCount(1);

        $movement = Movement::create([
            'device_id' => $this->device->id, 'external_id' => 'e1', 'card_number' => '7001', 'event_type' => '198914',
            'direction' => 'entry', 'location' => 'Portón', 'occurred_at' => $time, 'received_at' => now(), 'payload' => ['doorIndexCode' => '56'],
        ]);
        app(EventSnapshots::class)->attach($movement);

        $this->assertSame($movement->id, $snapshot->fresh()->movement_id);
        $this->actingAs($this->admin)->get(route('snapshots.show', $snapshot))->assertOk();
        $this->actingAs(User::factory()->create())->get(route('snapshots.show', $snapshot))->assertForbidden();
    }

    public function test_late_notifications_and_failed_cameras_leave_no_photo(): void
    {
        Exceptions::fake();
        $camera = $this->camera();
        Http::fake(['*' => Http::response('no autorizado', 401)]);
        $url = $this->webhookUrl();
        $event = fn ($time) => ['params' => ['events' => [['srcIndex' => '56', 'eventType' => 198914, 'happenTime' => $time->toIso8601String()]]]];

        $this->postJson($url, $event(now()->subMinutes(5)))->assertOk();
        Http::assertNothingSent();

        $this->postJson($url, $event(now()))->assertOk();
        $this->assertDatabaseCount('event_snapshots', 0);
        $this->assertStringContainsString('401', $camera->fresh()->last_error);
    }

    private function camera(): Camera
    {
        $camera = Camera::create(['name' => 'Carril', 'brand' => 'hikvision', 'base_url' => 'http://10.0.0.5', 'username' => 'admin', 'password' => 'secreta']);
        $camera->doors()->create(['device_id' => $this->device->id, 'door_index_code' => '56']);

        return $camera;
    }

    private function webhookUrl(): string
    {
        Settings::put([HikCentralEventController::TOKEN_SETTING => Crypt::encryptString('secreto')]);

        return '/api/hikcentral/events/secreto';
    }
}
