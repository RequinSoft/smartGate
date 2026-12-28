<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class RfidTag extends AuditedModel
{
    public function scopeAvailable(Builder $query): void
    {
        $query->whereNull('removed_at')->whereDoesntHave('activeAssignment')->whereDoesntHave('hikcentralVehicle')
            ->whereDoesntHave('assignments.provisionings', fn ($q) => $q->where('operation', 'delete')->where('status', '!=', 'applied'));
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(RfidAssignment::class);
    }

    public function activeAssignment(): HasOne
    {
        return $this->hasOne(RfidAssignment::class, 'active_tag_id');
    }

    public function hikcentralVehicle(): HasOne
    {
        return $this->hasOne(Vehicle::class, 'hikcentral_rfid_tag_id');
    }

    protected function casts(): array
    {
        return ['for_vehicles' => 'boolean', 'hikcentral_seen_at' => 'immutable_datetime', 'removed_at' => 'immutable_datetime'];
    }
}
