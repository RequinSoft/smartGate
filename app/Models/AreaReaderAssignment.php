<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AreaReaderAssignment extends AuditedModel
{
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
