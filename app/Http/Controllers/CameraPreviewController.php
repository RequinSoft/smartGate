<?php

namespace App\Http\Controllers;

use App\Models\Camera;
use App\Services\CameraClient;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Throwable;

class CameraPreviewController extends Controller
{
    public function __invoke(int $camera, CameraClient $client): Response
    {
        Gate::authorize('cameras.view');
        $camera = Camera::accessibleTo(auth()->user())->findOrFail($camera);
        try {
            $image = $client->snapshot($camera);
        } catch (Throwable $exception) {
            return response('No se pudo tomar la fotografía: '.$exception->getMessage(), 502, ['Content-Type' => 'text/plain; charset=utf-8']);
        }

        return response($image, 200, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'no-store']);
    }
}
