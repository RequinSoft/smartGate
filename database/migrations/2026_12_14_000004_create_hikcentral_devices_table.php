<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hikcentral_devices', function (Blueprint $table) {
            $table->id();
            $table->string('index_code')->unique();
            $table->string('name');
            $table->string('ip_address', 45)->nullable();
            $table->unsignedInteger('port')->nullable();
            $table->string('treaty_type', 64)->nullable();
            $table->string('code', 128)->nullable();
            $table->boolean('online')->nullable();
            $table->foreignId('device_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->timestamp('removed_at')->nullable();
            $table->timestamps();
        });
        DB::table('hikcentral_syncs')->insert(['resource' => 'devices', 'enabled' => false]);
    }

    public function down(): void
    {
        DB::table('hikcentral_syncs')->where('resource', 'devices')->delete();
        Schema::dropIfExists('hikcentral_devices');
    }
};
