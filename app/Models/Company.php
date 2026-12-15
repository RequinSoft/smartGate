<?php

namespace App\Models;

use App\Support\Audit;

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
}
