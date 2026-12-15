<?php

namespace App\Models;

class RfidTag extends AuditedModel
{
    protected function casts(): array
    {
        return ['for_vehicles' => 'boolean'];
    }
}
