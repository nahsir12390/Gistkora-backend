<?php

namespace App\Http\Controllers;

use App\Http\Responses\ApiResponse;
use App\Modules\Dating\DatingInteractionLists;
use App\Modules\Dating\ManageDatingInteractions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class DatingInteractionController
{
    public function __construct(private ManageDatingInteractions $interactions, private DatingInteractionLists $lists) {}

    public function like(Request $request): JsonResponse
    {
        return ApiResponse::success($this->interactions->like($request->user(), $this->candidate($request)))
            ->header('Cache-Control', 'no-store');
    }

    public function pass(Request $request): Response
    {
        $this->interactions->pass($request->user(), $this->candidate($request));

        return response()->noContent();
    }

    public function withdraw(Request $request, string $candidate): Response
    {
        $this->interactions->withdraw($request->user(), (int) $candidate);

        return response()->noContent();
    }

    public function unmatch(Request $request, string $match): Response
    {
        $this->interactions->unmatch($request->user(), (int) $match);

        return response()->noContent();
    }

    public function likes(Request $request): JsonResponse
    {
        return $this->page($request, false);
    }

    public function matches(Request $request): JsonResponse
    {
        return $this->page($request, true);
    }

    public function manage(Request $request): JsonResponse
    {
        $input = $request->validate([
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:30'],
            'cursor' => ['sometimes', 'required', 'string', 'max:1024'],
        ]);

        return ApiResponse::success($this->lists->manage(
            $request->user()->id, (int) ($input['per_page'] ?? 15), $input['cursor'] ?? null,
        ))->header('Cache-Control', 'no-store');
    }

    private function candidate(Request $request): int
    {
        return (int) $request->validate(['candidate_id' => ['required', 'integer', 'min:1']])['candidate_id'];
    }

    private function page(Request $request, bool $matches): JsonResponse
    {
        $input = $request->validate([
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:30'],
            'cursor' => ['sometimes', 'required', 'string', 'max:1024'],
        ]);

        return ApiResponse::success($this->lists->page(
            $request->user()->id, $matches, (int) ($input['per_page'] ?? 15), $input['cursor'] ?? null,
        ))->header('Cache-Control', 'no-store');
    }
}
