<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Vehicle extends AuditedModel
{
    use SoftDeletes;

    public const OWNERSHIP_TYPES = ['personal' => 'Personal', 'company' => 'De la empresa'];

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }

    public function isPersonal(): bool
    {
        return $this->ownership === 'personal';
    }

    public function isCompany(): bool
    {
        return $this->ownership === 'company';
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(RfidAssignment::class);
    }

    public function hikcentralRfidTag(): BelongsTo
    {
        return $this->belongsTo(RfidTag::class, 'hikcentral_rfid_tag_id');
    }
}
