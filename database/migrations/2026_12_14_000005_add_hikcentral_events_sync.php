<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hikcentral_syncs', function (Blueprint $table) {
            $table->timestamp('synced_until')->nullable();
        });
        DB::table('hikcentral_syncs')->insert(['resource' => 'events', 'enabled' => false]);
        // HikCentral returns linked cards without the Artemis userId header, so the setting is obsolete.
        DB::table('settings')->where('key', 'hikcentral_user_id')->delete();
    }

    public function down(): void
    {
        DB::table('hikcentral_syncs')->where('resource', 'events')->delete();
        Schema::table('hikcentral_syncs', function (Blueprint $table) {
            $table->dropColumn('synced_until');
        });
    }
};
