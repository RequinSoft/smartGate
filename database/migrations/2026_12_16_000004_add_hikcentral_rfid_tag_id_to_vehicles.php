<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vehicles', function (Blueprint $table): void {
            $table->foreignId('hikcentral_rfid_tag_id')->nullable()->unique()->constrained('rfid_tags')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('vehicles', function (Blueprint $table): void {
            $table->dropUnique(['hikcentral_rfid_tag_id']);
            $table->dropConstrainedForeignId('hikcentral_rfid_tag_id');
        });
    }
};
