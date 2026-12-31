<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AreaReaderAssignment extends AuditedModel
{
    protected static function booted(): void
    {
        parent::booted();

        static::creating(function (self $assignment): void {
            $assignment->company_id = Area::findOrFail($assignment->area_id)->company_id;
        });
    }

    protected function casts(): array
    {
        return ['started_at' => 'immutable_datetime', 'ended_at' => 'immutable_datetime'];
    }

    public function area(): BelongsTo
    {
        return $this->belongsTo(Area::class);
    }

    public function reader(): BelongsTo
    {
        return $this->belongsTo(DeviceReader::class, 'device_reader_id');
    }
}
