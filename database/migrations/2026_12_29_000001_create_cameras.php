<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    private const PERMISSIONS = ['cameras.view', 'cameras.create', 'cameras.edit', 'cameras.deactivate', 'cameras.reactivate', 'cameras.delete'];

    public function up(): void
    {
        Schema::create('cameras', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('brand', 20);
            $table->string('base_url');
            $table->unsignedSmallInteger('channel')->default(1);
            $table->string('username');
            $table->text('password');
            $table->boolean('active')->default(true);
            $table->string('last_error')->nullable();
            $table->timestamp('last_capture_at')->nullable();
            $table->timestamps();
        });
        Schema::create('camera_doors', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('camera_id')->constrained()->cascadeOnDelete();
            $table->foreignId('device_id')->constrained()->cascadeOnDelete();
            $table->string('door_index_code');
            $table->string('door_name')->nullable();
            $table->unique(['camera_id', 'door_index_code']);
            $table->index('door_index_code');
        });
        Schema::create('event_snapshots', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('camera_id')->nullable()->constrained()->nullOnDelete();
            $table->string('camera_name');
            $table->foreignId('device_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('movement_id')->nullable()->constrained()->nullOnDelete();
            $table->string('door_index_code');
            $table->string('card_number')->nullable();
            $table->char('event_key', 64)->unique();
            $table->timestamp('event_time')->nullable();
            $table->timestamp('captured_at')->nullable();
            $table->string('path')->nullable();
            $table->index(['device_id', 'door_index_code', 'event_time']);
        });

        foreach (self::PERMISSIONS as $name) {
            DB::table('permissions')->insertOrIgnore(['name' => $name, 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
        }
        $ids = DB::table('permissions')->where('guard_name', 'web')->whereIn('name', self::PERMISSIONS)->pluck('id');
        foreach (DB::table('roles')->where('name', 'Administrador')->where('guard_name', 'web')->pluck('id') as $role) {
            foreach ($ids as $id) {
                DB::table('role_has_permissions')->insertOrIgnore(['role_id' => $role, 'permission_id' => $id]);
            }
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Schema::dropIfExists('event_snapshots');
        Schema::dropIfExists('camera_doors');
        Schema::dropIfExists('cameras');
        DB::table('permissions')->whereIn('name', self::PERMISSIONS)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
