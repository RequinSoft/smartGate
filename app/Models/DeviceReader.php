<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A reader of an access device. Readers are discovered from events because HikCentral cannot list them.
 */
class DeviceReader extends AuditedModel
{
    public const DIRECTIONS = ['entry' => 'Entrada', 'exit' => 'Salida', 'unknown' => 'No determinado'];

    protected function casts(): array
    {
        return ['last_seen_at' => 'immutable_datetime'];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    public function label(): string
    {
        return $this->name ?: 'Lector '.$this->external_id;
    }

    public static function guessDirection(?string $name): string
    {
        return match (true) {
            (bool) preg_match('/\b(entrada|entry|ingreso|in)\b/iu', (string) $name) => 'entry',
            (bool) preg_match('/\b(salida|exit|egreso|out)\b/iu', (string) $name) => 'exit',
            default => 'unknown',
        };
    }

    /**
     * Movement direction: the reader's when known, otherwise the device's.
     */
    public static function directionFor(Device $device, ?self $reader): string
    {
        return $reader && $reader->direction !== 'unknown' ? $reader->direction : $device->direction;
    }
}
