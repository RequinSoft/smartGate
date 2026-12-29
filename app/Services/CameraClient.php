<?php

namespace App\Services;

use App\Models\Camera;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class CameraClient
{
    private const MAX_BYTES = 8 * 1024 * 1024;

    public function snapshot(Camera $camera): string
    {
        // Cameras ship with self-signed certificates; digest authentication never sends the password itself.
        $response = Http::withDigestAuth($camera->username, $camera->password)
            ->connectTimeout(3)->timeout(8)
            ->withOptions(['verify' => false, 'allow_redirects' => false, 'progress' => function ($total, $downloaded): void {
                if ($downloaded > self::MAX_BYTES) {
                    throw new RuntimeException('La cámara envió una imagen demasiado grande.');
                }
            }])
            ->get($camera->snapshotUrl());
        if (! $response->successful()) {
            throw new RuntimeException('La cámara respondió con HTTP '.$response->status().'.');
        }
        $image = $response->body();
        if (! str_starts_with($image, "\xFF\xD8\xFF") || strlen($image) > self::MAX_BYTES) {
            throw new RuntimeException('La cámara no devolvió una imagen JPEG válida.');
        }

        return $image;
    }
}
