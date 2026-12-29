<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CameraDoor extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    public function camera(): BelongsTo
    {
        return $this->belongsTo(Camera::class);
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }
}
