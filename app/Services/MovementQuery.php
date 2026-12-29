<?php

namespace App\Services;

use App\Models\Movement;
use App\Models\User;
use App\Support\CompanyAccess;
use App\Support\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Validator;

class MovementQuery
{
    public static function filters(array $input): array
    {
        return Validator::make($input, [
            'from' => 'required|date_format:Y-m-d',
            'to' => 'required|date_format:Y-m-d|after_or_equal:from',
            'person' => 'nullable|integer|exists:people,id',
            'vehicle' => 'nullable|integer|exists:vehicles,id',
            'device' => 'nullable|integer|exists:devices,id',
            'card' => 'nullable|string|max:32',
        ])->validate();
    }

    public static function build(array $filters, ?User $user = null): Builder
    {
        $query = Movement::with(['person', 'vehicle', 'device', 'reader', 'snapshots'])
            ->where('occurred_at', '>=', CarbonImmutable::parse($filters['from'], Settings::timezone())->startOfDay()->utc())
            ->where('occurred_at', '<', CarbonImmutable::parse($filters['to'], Settings::timezone())->addDay()->startOfDay()->utc())
            ->when($filters['person'] ?? null, fn ($q, $id) => $q->where('person_id', $id))
            ->when($filters['vehicle'] ?? null, fn ($q, $id) => $q->where('vehicle_id', $id))
            ->when($filters['device'] ?? null, fn ($q, $id) => $q->where('device_id', $id))
            ->when($filters['card'] ?? null, fn ($q, $card) => $q->where('card_number', $card))
            ->orderByDesc('occurred_at')->orderByDesc('id');

        $user ??= auth()->user();

        return $user instanceof User ? app(CompanyAccess::class)->constrainMovements($query, $user) : $query;
    }
}
