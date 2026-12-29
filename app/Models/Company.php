<?php

namespace App\Models;

use App\Support\Audit;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Company extends AuditedModel
{
    protected $fillable = ['name', 'short_name', 'location'];

    protected static function booted(): void
    {
        parent::booted();

        static::deleted(fn (Company $company) => Audit::record('deleted', $company, [
            'before' => $company->attributesToArray(),
        ]));
    }

    public function devices(): HasMany
    {
        return $this->hasMany(Device::class);
    }

    public function hikcentralGroups(): BelongsToMany
    {
        return $this->belongsToMany(Group::class, 'company_hikcentral_group');
    }

    /**
     * New devices are linked automatically only when there is no choice to make.
     */
    public static function onlyOne(): ?self
    {
        $companies = self::query()->limit(2)->get();

        return $companies->count() === 1 ? $companies->first() : null;
    }
}
