<?php

namespace App\Models;

use App\Support\Audit;
use App\Support\CompanyAccess;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Hidden(['password', 'username'])]
class Camera extends AuditedModel
{
    public const BRANDS = ['axis' => 'Axis', 'hikvision' => 'Hikvision'];

    protected static function booted(): void
    {
        parent::booted();

        static::deleted(fn (Camera $camera) => Audit::record('deleted', $camera, [
            'before' => $camera->attributesToArray(),
        ]));
    }

    public function doors(): HasMany
    {
        return $this->hasMany(CameraDoor::class);
    }

    /** Cameras whose doors all belong to devices of the user's companies. */
    public function scopeAccessibleTo(Builder $query, User $user): void
    {
        $companyIds = app(CompanyAccess::class)->companyIds($user);
        if ($companyIds !== null) {
            $query->has('doors')->whereDoesntHave('doors', fn (Builder $doors) => $doors->whereDoesntHave('device',
                fn (Builder $devices) => $devices->whereIn('company_id', $companyIds)));
        }
    }

    public function snapshotUrl(): string
    {
        return rtrim($this->base_url, '/').($this->brand === 'axis'
            ? '/axis-cgi/jpg/image.cgi?camera='.$this->channel
            : '/ISAPI/Streaming/channels/'.$this->channel.'01/picture');
    }

    protected function casts(): array
    {
        return [
            'password' => 'encrypted',
            'active' => 'boolean',
            'channel' => 'integer',
            'last_capture_at' => 'immutable_datetime',
        ];
    }
}
