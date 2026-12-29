<?php

namespace App\Http\Controllers;

use App\Models\EventSnapshot;
use App\Support\CompanyAccess;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class EventSnapshotController extends Controller
{
    public function __invoke(EventSnapshot $snapshot): StreamedResponse
    {
        Gate::authorize('movements.view');
        abort_unless(app(CompanyAccess::class)->canAccessCompany(auth()->user(), $snapshot->device?->company_id), 404);
        abort_unless($snapshot->path && Storage::disk('local')->exists($snapshot->path), 404);

        return Storage::disk('local')->response($snapshot->path, null, ['Cache-Control' => 'private, max-age=86400']);
    }
}
