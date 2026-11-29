<?php

namespace App\Http\Controllers;

use App\Http\Responses\ApiResponse;
use App\Modules\Safety\ReportUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class SafetyController
{
    public function report(Request $request, ReportUser $reports): JsonResponse
    {
        $input = $request->validate([
            'target_user_id' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', Rule::in(ReportUser::REASONS)],
        ]);
        $reports->submit($request->user(), (int) $input['target_user_id'], $input['reason']);

        return ApiResponse::success(['received' => true], 202)->header('Cache-Control', 'no-store');
    }
}
