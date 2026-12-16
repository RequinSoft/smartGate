<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('people', function (Blueprint $table) {
            $table->foreignId('company_id')->nullable()->after('id')->constrained()->nullOnDelete();
        });

        Schema::table('vehicles', function (Blueprint $table) {
            $table->foreignId('company_id')->nullable()->after('id')->constrained()->nullOnDelete();
        });

        Schema::table('rfid_tags', function (Blueprint $table) {
            $table->foreignId('company_id')->nullable()->after('id')->constrained()->nullOnDelete();
        });

        DB::table('rfid_assignments')
            ->leftJoin('people', 'people.id', '=', 'rfid_assignments.person_id')
            ->leftJoin('vehicles', 'vehicles.id', '=', 'rfid_assignments.vehicle_id')
            ->whereNull('rfid_assignments.revoked_at')
            ->where(fn ($query) => $query->whereNotNull('people.company_id')->orWhereNotNull('vehicles.company_id'))
            ->select('rfid_assignments.id as assignment_id', 'rfid_assignments.rfid_tag_id', DB::raw('COALESCE(people.company_id, vehicles.company_id) as company_id'))
            ->chunkById(500, function ($assignments): void {
                foreach ($assignments as $assignment) {
                    DB::table('rfid_tags')->where('id', $assignment->rfid_tag_id)
                        ->whereNull('company_id')->update(['company_id' => $assignment->company_id]);
                }
            }, 'rfid_assignments.id', 'assignment_id');

        Schema::create('company_role', function (Blueprint $table) {
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('role_id')->constrained()->cascadeOnDelete();
            $table->primary(['company_id', 'role_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('company_role');

        Schema::table('vehicles', function (Blueprint $table) {
            $table->dropConstrainedForeignId('company_id');
        });

        Schema::table('rfid_tags', function (Blueprint $table) {
            $table->dropConstrainedForeignId('company_id');
        });

        Schema::table('people', function (Blueprint $table) {
            $table->dropConstrainedForeignId('company_id');
        });
    }
};
