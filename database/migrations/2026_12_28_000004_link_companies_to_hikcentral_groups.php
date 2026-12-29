<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('company_hikcentral_group', function (Blueprint $table) {
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('group_id')->unique()->constrained('groups')->cascadeOnDelete();
            $table->primary(['company_id', 'group_id']);
        });
        Schema::table('people', function (Blueprint $table) {
            $table->string('hikcentral_org_code')->nullable()->index();
            $table->boolean('company_from_hikcentral')->default(false);
        });

        DB::table('people')->whereNotNull('hikcentral_id')->whereNotNull('group_id')
            ->whereExists(fn ($query) => $query->selectRaw('1')->from('groups')
                ->whereColumn('groups.id', 'people.group_id')->whereNotNull('groups.hikcentral_index_code'))
            ->update(['hikcentral_org_code' => DB::table('groups')->select('hikcentral_index_code')->whereColumn('groups.id', 'people.group_id')]);
    }

    public function down(): void
    {
        Schema::dropIfExists('company_hikcentral_group');
        Schema::table('people', function (Blueprint $table) {
            $table->dropIndex(['hikcentral_org_code']);
            $table->dropColumn(['hikcentral_org_code', 'company_from_hikcentral']);
        });
    }
};
