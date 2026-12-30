<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('areas', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('parent_id')->nullable()->constrained('areas')->restrictOnDelete();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('area_reader_assignments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('area_id')->constrained()->restrictOnDelete();
            $table->foreignId('device_reader_id')->constrained()->cascadeOnDelete();
            $table->timestamp('started_at');
            $table->timestamp('ended_at')->nullable();
            $table->unsignedBigInteger('after_movement_id')->default(0);
            $table->timestamps();
            $table->index(['device_reader_id', 'started_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('area_reader_assignments');
        Schema::dropIfExists('areas');
    }
};
