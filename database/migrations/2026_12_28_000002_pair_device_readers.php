<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('device_readers', function (Blueprint $table): void {
            $table->foreignId('paired_reader_id')->nullable()->unique()->constrained('device_readers')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('device_readers', function (Blueprint $table): void {
            $table->dropUnique(['paired_reader_id']);
            $table->dropConstrainedForeignId('paired_reader_id');
        });
    }
};
