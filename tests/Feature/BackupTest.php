<?php

namespace Tests\Feature;

use App\Jobs\RestoreBackup;
use App\Jobs\RunBackup;
use App\Livewire\Workspace;
use App\Models\User;
use App\Services\BackupRestorer;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;
use ZipArchive;

class BackupTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    public function test_real_backup_without_password_or_app_key_contains_database_dump_and_excludes_environment(): void
    {
        if (config('database.default') !== 'mysql') {
            $this->markTestSkipped('Esta verificación real requiere MySQL/MariaDB y mysqldump.');
        }
        Notification::fake();
        Storage::fake('backups');
        config([
            'backup.backup.name' => 'smartgate-backup-test',
            'backup.backup.password' => null,
            'backup.backup.source.databases' => ['mysql'],
            'app.key' => null,
        ]);
        (new RunBackup)->handle();
        $files = Storage::disk('backups')->allFiles('smartgate-backup-test');
        $this->assertCount(1, $files);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open(Storage::disk('backups')->path($files[0])));
        $dumpFound = false;
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $name = $zip->getNameIndex($index);
            $this->assertStringNotContainsString('.env', $name);
            if (str_ends_with($name, '.sql')) {
                $dumpFound = true;
                $this->assertSame(ZipArchive::EM_NONE, $zip->statIndex($index)['encryption_method']);
                $dump = $zip->getFromIndex($index);
                $this->assertIsString($dump);
                $this->assertStringContainsString('CREATE TABLE `rfid_assignments`', $dump);
                $this->assertStringContainsString('CREATE TABLE `activity_log`', $dump);
            }
        }
        $zip->close();
        $this->assertTrue($dumpFound);
        $this->assertDatabaseHas('activity_log', ['description' => 'backup.completed']);
        Storage::disk('backups')->delete($files);
    }

    public function test_administrators_can_download_private_backups(): void
    {
        Storage::fake('backups');
        config(['backup.backup.name' => 'smartgate-backup-test']);
        $filename = 'smartgate-backup-test-2026-12-18-120000.zip';
        Storage::disk('backups')->put('smartgate-backup-test/'.$filename, 'private archive');
        $admin = User::factory()->create()->assignRole('Administrador');

        Livewire::actingAs($admin)->test(Workspace::class, ['section' => 'backups'])
            ->assertSee($filename)
            ->assertSee(route('backups.download', ['backup' => $filename]))
            ->assertSee(route('backups.restore', ['backup' => $filename]));

        $this->actingAs($admin)->get(route('backups.download', ['backup' => $filename]))
            ->assertDownload($filename);
    }

    public function test_restore_requires_admin_confirmation_and_dispatches_a_job(): void
    {
        Storage::fake('backups');
        config(['backup.backup.name' => 'smartgate-backup-test']);
        $filename = 'smartgate-backup-test-2026-12-18-120000.zip';
        Storage::disk('backups')->put('smartgate-backup-test/'.$filename, 'private archive');
        $admin = User::factory()->create()->assignRole('Administrador');
        Bus::fake();

        $this->actingAs($admin)
            ->post(route('backups.restore', ['backup' => $filename]), ['confirmation' => 'NO'])
            ->assertSessionHasErrors('confirmation');

        $this->post(route('backups.restore', ['backup' => $filename]), ['confirmation' => 'RESTAURAR'])
            ->assertRedirect(route('backups'))
            ->assertSessionHas('status');

        Bus::assertChained([
            new RunBackup,
            new RestoreBackup($filename, $admin->id),
        ]);
    }

    public function test_administrator_can_upload_and_validate_an_encrypted_backup(): void
    {
        Storage::fake('backups');
        config([
            'backup.backup.name' => 'smartgate-backup-test',
            'backup.backup.password' => 'test-archive-password',
        ]);
        $admin = User::factory()->create()->assignRole('Administrador');
        $archivePath = $this->sqliteArchive('test-archive-password');
        $upload = UploadedFile::fake()->createWithContent('server-backup.zip', file_get_contents($archivePath));
        unlink($archivePath);

        $this->actingAs($admin)->post(route('backups.upload'), ['backup_file' => $upload])
            ->assertRedirect(route('backups'))
            ->assertSessionHas('status');

        $archives = Storage::disk('backups')->files('smartgate-backup-test');
        $this->assertCount(1, $archives);
        $this->assertStringStartsWith('uploaded-', basename($archives[0]));
        Livewire::actingAs($admin)->test(Workspace::class, ['section' => 'backups'])
            ->assertSee(basename($archives[0]));
    }

    public function test_upload_rejects_an_archive_with_the_wrong_password(): void
    {
        Storage::fake('backups');
        config([
            'backup.backup.name' => 'smartgate-backup-test',
            'backup.backup.password' => 'destination-password',
        ]);
        $admin = User::factory()->create()->assignRole('Administrador');
        $archivePath = $this->sqliteArchive('test-archive-password');
        $upload = UploadedFile::fake()->createWithContent('server-backup.zip', file_get_contents($archivePath));
        unlink($archivePath);

        $this->actingAs($admin)->post(route('backups.upload'), ['backup_file' => $upload])
            ->assertSessionHasErrors('backup_file');

        $this->assertSame([], Storage::disk('backups')->allFiles());
    }

    public function test_administrator_can_upload_unencrypted_archive_without_password(): void
    {
        Storage::fake('backups');
        config([
            'backup.backup.name' => 'smartgate-backup-test',
            'backup.backup.password' => null,
        ]);
        $admin = User::factory()->create()->assignRole('Administrador');
        $archivePath = $this->sqliteArchive(null);
        $upload = UploadedFile::fake()->createWithContent('server-backup.zip', file_get_contents($archivePath));
        unlink($archivePath);

        $this->actingAs($admin)->post(route('backups.upload'), ['backup_file' => $upload])
            ->assertRedirect(route('backups'))
            ->assertSessionHas('status');

        $this->assertCount(1, Storage::disk('backups')->files('smartgate-backup-test'));
    }

    public function test_unencrypted_archive_can_be_validated_without_password_or_app_key(): void
    {
        config(['backup.backup.password' => null, 'app.key' => null]);
        $archivePath = $this->sqliteArchive(null);

        try {
            app(BackupRestorer::class)->validateArchive($archivePath);
        } finally {
            unlink($archivePath);
        }
    }

    public function test_operator_cannot_use_backup_download_or_restore_routes_even_with_permission(): void
    {
        Storage::fake('backups');
        config(['backup.backup.name' => 'smartgate-backup-test']);
        $filename = 'smartgate-backup-test-2026-12-18-120000.zip';
        Storage::disk('backups')->put('smartgate-backup-test/'.$filename, 'private archive');
        $operator = User::factory()->create()->assignRole('Operador');
        $operator->givePermissionTo(['backups.download', 'backups.restore', 'backups.upload']);

        $this->actingAs($operator)->get(route('backups.download', ['backup' => $filename]))->assertForbidden();
        $this->post(route('backups.restore', ['backup' => $filename]), ['confirmation' => 'RESTAURAR'])->assertForbidden();
        $this->post(route('backups.upload'), ['backup_file' => UploadedFile::fake()->create('server-backup.zip')])->assertForbidden();
    }

    public function test_restore_replaces_sqlite_data_and_private_files_from_an_encrypted_backup(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('La restauración directa de esta prueba requiere una base SQLite aislada.');
        }

        $databasePath = tempnam(sys_get_temp_dir(), 'smartgate-restore-db-');
        config([
            'database.connections.backup_restore_test' => [
                'driver' => 'sqlite',
                'database' => $databasePath,
                'prefix' => '',
                'foreign_key_constraints' => true,
            ],
            'database.default' => 'backup_restore_test',
        ]);
        DB::purge('backup_restore_test');
        DB::connection()->statement('CREATE TABLE obsolete_records (id INTEGER PRIMARY KEY, label TEXT)');
        DB::connection()->table('obsolete_records')->insert(['label' => 'old']);

        Storage::fake('backups');
        Storage::fake('local');
        config([
            'backup.backup.name' => 'smartgate-backup-test',
            'backup.backup.password' => 'test-archive-password',
        ]);
        Storage::disk('local')->put('obsolete.txt', 'remove me');

        $archivePath = $this->sqliteArchive('test-archive-password');

        $filename = 'smartgate-backup-test-2026-12-18-120000.zip';
        Storage::disk('backups')->put('smartgate-backup-test/'.$filename, file_get_contents($archivePath));
        unlink($archivePath);

        try {
            app(BackupRestorer::class)->restore($filename);

            $this->assertSame('restored', DB::table('restored_records')->value('label'));
            $this->assertFalse(Schema::hasTable('obsolete_records'));
            Storage::disk('local')->assertExists('restored/photo.txt');
            Storage::disk('local')->assertMissing('obsolete.txt');
        } finally {
            DB::purge('backup_restore_test');
            config(['database.default' => 'sqlite']);
            unlink($databasePath);
        }
    }

    private function sqliteArchive(?string $password): string
    {
        $archivePath = tempnam(sys_get_temp_dir(), 'smartgate-backup-');
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($archivePath, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        $dump = 'sqlite3-test.sql';
        $private = 'var/www/html/smartGate/storage/app/private/restored/photo.txt';
        $this->assertTrue($zip->addFromString($dump, 'CREATE TABLE restored_records (id INTEGER PRIMARY KEY, label TEXT); INSERT INTO restored_records VALUES (1, \'restored\');'));
        $this->assertTrue($zip->addFromString($private, 'restored file'));
        if ($password !== null) {
            $zip->setPassword($password);
            $this->assertTrue($zip->setEncryptionName($dump, ZipArchive::EM_AES_256));
            $this->assertTrue($zip->setEncryptionName($private, ZipArchive::EM_AES_256));
        }
        $this->assertTrue($zip->close());

        return $archivePath;
    }
}
