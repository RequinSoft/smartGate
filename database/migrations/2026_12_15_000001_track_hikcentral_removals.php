<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('groups', function (Blueprint $table) {
            // Set when the group disappears from HikCentral; the group is then inactive.
            $table->timestamp('removed_at')->nullable();
        });
        Schema::table('rfid_tags', function (Blueprint $table) {
            // Only tags read from HikCentral are checked for removal.
            $table->timestamp('hikcentral_seen_at')->nullable();
            $table->timestamp('removed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('groups', function (Blueprint $table) {
            $table->dropColumn('removed_at');
        });
        Schema::table('rfid_tags', function (Blueprint $table) {
            $table->dropColumn(['hikcentral_seen_at', 'removed_at']);
        });
    }
};
