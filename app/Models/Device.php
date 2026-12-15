<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Hidden(['password', 'username'])]
class Device extends AuditedModel
{
    public function readers(): HasMany
    {
        return $this->hasMany(DeviceReader::class);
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
