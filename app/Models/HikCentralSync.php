<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class HikCentralSync extends Model
{
    public const RESOURCES = [
        'people' => 'Personas',
        'groups' => 'Grupos',
        'cards' => 'Tarjetas',
        'photos' => 'Fotos',
        'devices' => 'Dispositivos',
        'events' => 'Eventos',
    ];

    public const MAX_INTERVAL = 10080;

    protected $table = 'hikcentral_syncs';

    protected $primaryKey = 'resource';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $fillable = ['enabled', 'interval_minutes', 'configured_by', 'last_started_at', 'synced_until'];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'interval_minutes' => 'integer',
            'last_started_at' => 'immutable_datetime',
            'synced_until' => 'immutable_datetime',
        ];
    }

    public function scopeEnabled(Builder $query): Builder
    {
        return $query->where('enabled', true);
    }

    public function isDue(): bool
    {
        return $this->enabled && $this->interval_minutes > 0
            && ($this->last_started_at === null || $this->last_started_at->addMinutes($this->interval_minutes)->lte(now()));
    }
}
