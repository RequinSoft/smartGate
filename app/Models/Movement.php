<?php

namespace App\Models;

use App\Support\HikCentralEventTypes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Movement extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['occurred_at' => 'immutable_datetime', 'received_at' => 'immutable_datetime', 'payload' => 'array'];
    }

    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class)->withTrashed();
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    public function reader(): BelongsTo
    {
        return $this->belongsTo(DeviceReader::class, 'device_reader_id');
    }

    public function snapshots(): HasMany
    {
        return $this->hasMany(EventSnapshot::class)->orderBy('id');
    }

    /**
     * Human-readable passage: denied attempts are not reported as an entry or exit.
     */
    public function passage(): string
    {
        $outcome = HikCentralEventTypes::outcome($this->event_type);

        return match ($this->direction) {
            'entry' => match ($outcome) {
                'granted' => 'Entró', 'denied' => 'Entrada denegada', default => 'Entrada'
            },
            'exit' => match ($outcome) {
                'granted' => 'Salió', 'denied' => 'Salida denegada', default => 'Salida'
            },
            default => $outcome === 'denied' ? 'Acceso denegado' : 'Sentido no determinado',
        };
    }
}
