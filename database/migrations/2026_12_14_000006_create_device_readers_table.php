<?php

use App\Models\DeviceReader;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('device_readers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_id')->constrained()->cascadeOnDelete();
            $table->string('external_id');
            $table->string('name')->nullable();
            $table->string('door_index_code')->nullable();
            $table->string('door_name')->nullable();
            $table->string('direction')->default('unknown');
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
            $table->unique(['device_id', 'external_id']);
        });
        Schema::table('movements', function (Blueprint $table) {
            $table->foreignId('device_reader_id')->nullable()->after('device_id')->constrained()->nullOnDelete();
        });

        // Readers seen in HikCentral events that were already recorded.
        DB::table('movements')->where('external_id', 'like', 'hikcentral:%')->orderBy('id')->each(function (object $movement): void {
            $payload = json_decode($movement->payload, true) ?: [];
            $code = isset($payload['readerIndexCode']) ? (string) $payload['readerIndexCode'] : '';
            if ($code === '') {
                return;
            }
            $reader = DB::table('device_readers')->where('device_id', $movement->device_id)->where('external_id', $code)->first();
            if (! $reader) {
                $name = isset($payload['readerName']) ? (string) $payload['readerName'] : null;
                DB::table('device_readers')->insert([
                    'device_id' => $movement->device_id, 'external_id' => $code, 'name' => $name,
                    'door_index_code' => isset($payload['doorIndexCode']) ? (string) $payload['doorIndexCode'] : null,
                    'door_name' => $payload['doorName'] ?? null, 'direction' => DeviceReader::guessDirection($name),
                    'last_seen_at' => $movement->occurred_at, 'created_at' => now(), 'updated_at' => now(),
                ]);
                $reader = DB::table('device_readers')->where('device_id', $movement->device_id)->where('external_id', $code)->first();
            } elseif ($reader->last_seen_at < $movement->occurred_at) {
                DB::table('device_readers')->where('id', $reader->id)->update(['last_seen_at' => $movement->occurred_at]);
            }
            DB::table('movements')->where('id', $movement->id)->update(array_filter([
                'device_reader_id' => $reader->id,
                'direction' => $reader->direction !== 'unknown' ? $reader->direction : null,
            ]));
        });
    }

    public function down(): void
    {
        Schema::table('movements', function (Blueprint $table) {
            $table->dropConstrainedForeignId('device_reader_id');
        });
        Schema::dropIfExists('device_readers');
    }
};
