<?php

namespace App\Http\Controllers;

use App\Models\Person;
use App\Support\CompanyAccess;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PersonPhotoController extends Controller
{
    public function __invoke(Person $person): StreamedResponse
    {
        Gate::authorize('people.manage');
        abort_unless(app(CompanyAccess::class)->constrain(Person::query(), 'people.company_id', request()->user())
            ->whereKey($person->id)->exists(), 404);
        $path = $person->hikcentral_photo_path;
        $disk = Storage::disk('local');
        abort_unless($path && $disk->exists($path), 404);

        return $disk->response($path, headers: [
            'Content-Type' => str_ends_with($path, '.png') ? 'image/png' : 'image/jpeg',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
