<?php

namespace App\Models;

use App\Support\Audit;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Hidden(['password', 'username'])]
class Device extends AuditedModel
{
    protected static function booted(): void
    {
        parent::booted();

        static::updating(function (Device $device): void {
            if ($device->isDirty('company_id')) {
                AreaReaderAssignment::whereNull('ended_at')
                    ->whereIn('device_reader_id', $device->readers()->select('id'))
                    ->get()->each->update(['ended_at' => now()]);
            }
        });

        static::deleted(fn (Device $device) => Audit::record('deleted', $device, [
            'before' => $device->attributesToArray(),
        ]));
    }

    public function readers(): HasMany
    {
        return $this->hasMany(DeviceReader::class);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    protected function casts(): array
    {
        return [
            'password' => 'encrypted',
            'read_enabled' => 'boolean',
            'write_enabled' => 'boolean',
            'last_polled_at' => 'immutable_datetime',
            'online' => 'boolean',
        ];
    }
}
