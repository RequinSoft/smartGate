<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('areas', function (Blueprint $table): void {
            $table->unsignedBigInteger('occupancy_after_assignment_id')->default(0);
        });
        Schema::table('area_reader_assignments', function (Blueprint $table): void {
            $table->foreignId('company_id')->nullable();
        });
        DB::table('area_reader_assignments')->update([
            'company_id' => DB::table('areas')->select('company_id')
                ->whereColumn('areas.id', 'area_reader_assignments.area_id'),
        ]);
        Schema::table('area_reader_assignments', function (Blueprint $table): void {
            $table->foreignId('company_id')->nullable(false)->change();
            $table->foreign('company_id')->references('id')->on('companies')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('No se puede revertir el historial de empresas de las áreas sin perder su alcance. Restaure un respaldo.');
    }
};
