<?php

namespace App\Http\Controllers;

use App\Http\Responses\ApiResponse;
use App\Modules\Dating\DatingDiscovery;
use App\Modules\Safety\ReportUser;
use App\Modules\SocialGraph\SocialGraph;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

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

    public function report(Request $request, string $candidate, DatingDiscovery $discovery, ReportUser $reports): JsonResponse
    {
        $input = $request->validate(['reason' => ['required', 'string', Rule::in($reports::REASONS)]]);
        $reports->submit($request->user(), $discovery->safetyTarget($request->user()->id, $candidate), $input['reason']);

        return ApiResponse::success(['received' => true], 202)->header('Cache-Control', 'no-store');
    }

    public function block(Request $request, string $candidate, DatingDiscovery $discovery, SocialGraph $graph): Response
    {
        $graph->block($request->user(), $discovery->safetyTarget($request->user()->id, $candidate));

        return response()->noContent();
    }

    public function show(Request $request, string $candidate, DatingDiscovery $discovery): JsonResponse
    {
        return ApiResponse::success($discovery->detail($request->user()->id, $candidate))
            ->header('Cache-Control', 'no-store');
    }
}
