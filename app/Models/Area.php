<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Area extends AuditedModel
{
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }
}
