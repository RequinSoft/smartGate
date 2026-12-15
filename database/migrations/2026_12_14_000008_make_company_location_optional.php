<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->text('location')->nullable()->change();
        });
    }

    public function down(): void
    {
        DB::table('companies')->whereNull('location')->update(['location' => '']);
        Schema::table('companies', function (Blueprint $table) {
            $table->text('location')->nullable(false)->change();
        });
    }
};
