<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hikcentral_syncs', function (Blueprint $table) {
            $table->string('resource', 16)->primary();
            $table->boolean('enabled')->default(false);
            $table->unsignedSmallInteger('interval_minutes')->default(0);
            $table->timestamp('last_started_at')->nullable();
            $table->foreignId('configured_by')->nullable()->constrained('users')->nullOnDelete();
        });
        DB::table('hikcentral_syncs')->insert([
            ['resource' => 'people', 'enabled' => true],
            ['resource' => 'groups', 'enabled' => false],
            ['resource' => 'cards', 'enabled' => false],
            ['resource' => 'photos', 'enabled' => false],
        ]);
        Schema::table('groups', function (Blueprint $table) {
            $table->unsignedBigInteger('external_id')->nullable()->change();
            $table->string('hikcentral_index_code')->nullable()->unique();
        });
        Schema::table('people', function (Blueprint $table) {
            $table->string('hikcentral_photo_path')->nullable();
        });
    }

    public function down(): void
    {
        DB::table('groups')->whereNotNull('hikcentral_index_code')->delete();
        Schema::table('groups', function (Blueprint $table) {
            $table->dropUnique(['hikcentral_index_code']);
            $table->dropColumn('hikcentral_index_code');
            $table->unsignedBigInteger('external_id')->nullable(false)->change();
        });
        Schema::table('people', function (Blueprint $table) {
            $table->dropColumn('hikcentral_photo_path');
        });
        Schema::dropIfExists('hikcentral_syncs');
    }
};
