<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Company vehicles carry their own RFID without a responsible person.
        Schema::table('rfid_assignments', function (Blueprint $table) {
            $table->foreignId('person_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('rfid_assignments', function (Blueprint $table) {
            $table->foreignId('person_id')->nullable(false)->change();
        });
    }
};
