<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rfid_tags', function (Blueprint $table) {
            $table->string('hikcentral_name')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('rfid_tags', function (Blueprint $table) {
            $table->dropColumn('hikcentral_name');
        });
    }
};
