<?php

namespace App\Http\Controllers;

use App\Http\Responses\ApiResponse;
use App\Modules\Dating\DatingDiscovery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class DatingDiscoveryController
{
    public function index(Request $request, DatingDiscovery $discovery): JsonResponse
    {
        $input = $request->validate([
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:30'],
            'cursor' => ['sometimes', 'required', 'string', 'max:1024'],
        ]);

        return ApiResponse::success($discovery->page(
            $request->user()->id,
            (int) ($input['per_page'] ?? 15),
            $input['cursor'] ?? null,
        ))->header('Cache-Control', 'no-store');
    }

    public function show(Request $request, string $candidate, DatingDiscovery $discovery): JsonResponse
    {
        return ApiResponse::success($discovery->detail($request->user()->id, $candidate))
            ->header('Cache-Control', 'no-store');
    }
}
