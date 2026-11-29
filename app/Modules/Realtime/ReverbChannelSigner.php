<?php

namespace App\Modules\Realtime;

use App\Http\Responses\ApiException;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Broadcast;

final class ReverbChannelSigner
{
    public const SOCKET_RULE = 'regex:/\A[0-9]{1,20}\.[0-9]{1,20}\z/';

    public function sign(Request $request, string $pattern, Closure $authorize, string $errorCode): JsonResponse
    {
        foreach (['key', 'secret', 'app_id'] as $setting) {
            if (blank(config('broadcasting.connections.reverb.'.$setting))) {
                throw new ApiException(503, $errorCode, 'Broadcasting is temporarily unavailable.');
            }
        }
        $driver = Broadcast::connection('reverb');
        $driver->channel($pattern, $authorize);

        return response()->json($driver->auth($request))->header('Cache-Control', 'no-store');
    }
}
