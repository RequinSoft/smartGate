<?php

namespace App\Http\Controllers;

use App\Services\EventSnapshots;
use App\Support\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;

use function Illuminate\Support\defer;

class HikCentralEventController extends Controller
{
    public const TOKEN_SETTING = 'hikcentral_event_token';

    public function __invoke(Request $request, string $token): JsonResponse
    {
        $stored = Settings::get(self::TOKEN_SETTING);
        abort_unless($stored && hash_equals(Crypt::decryptString($stored), $token), 404);
        $payload = $request->json()->all();
        // Answer HikCentral first, then take the photos without waiting for the queue.
        defer(fn () => app(EventSnapshots::class)->handle($payload));

        return response()->json(['code' => '0', 'msg' => 'success']);
    }
}
