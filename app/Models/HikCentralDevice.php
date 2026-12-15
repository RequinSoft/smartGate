<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Device catalog read from HikCentral. Entries only become system devices when an administrator adds them.
 */
class HikCentralDevice extends Model
{
    protected $table = 'hikcentral_devices';

    protected $fillable = ['index_code', 'name', 'ip_address', 'port', 'treaty_type', 'code', 'online', 'removed_at'];

    protected function casts(): array
    {
        return [
            'port' => 'integer',
            'online' => 'boolean',
            'removed_at' => 'immutable_datetime',
        ];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }
}
