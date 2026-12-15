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
            $table->text('location')->change();
        });
    }

    public function down(): void
    {
        $length = DB::connection()->getDriverName() === 'sqlite' ? 'length' : 'char_length';
        if (DB::table('companies')->whereRaw("$length(location) > ?", [255])->exists()) {
            throw new RuntimeException('Acorte las ubicaciones de empresas a 255 caracteres antes de revertir esta migración.');
        }

        Schema::table('companies', function (Blueprint $table) {
            $table->string('location')->change();
        });
    }
};
