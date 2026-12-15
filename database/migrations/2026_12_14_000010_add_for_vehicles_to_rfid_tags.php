<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rfid_tags', function (Blueprint $table) {
            // Tags read from the HikCentral vehicle group may only be assigned to vehicles.
            $table->boolean('for_vehicles')->default(false)->after('number');
        });
    }

    public function down(): void
    {
        Schema::table('rfid_tags', function (Blueprint $table) {
            $table->dropColumn('for_vehicles');
        });
    }
};
