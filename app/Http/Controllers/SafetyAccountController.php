<?php

namespace App\Http\Controllers;

use App\Http\Responses\ApiResponse;
use App\Modules\Feed\FeedPage;
use App\Modules\Safety\Moderation\Appeals;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

final class SafetyAccountController
{
    public function status(Request $request): JsonResponse
    {
        $user = $request->user();
        $restriction = DB::table('account_restrictions as restriction')
            ->join('moderation_decisions as decision', 'decision.id', '=', 'restriction.decision_id')
            ->where('restriction.user_id', $user->id)->whereNull('restriction.ended_at')
            ->first(['restriction.decision_id', 'decision.reason', 'restriction.created_at', 'restriction.expires_at']);

        return $this->json(['account_status' => $user->account_status, 'adult_eligibility_status' => $user->adultEligibilityStatus(), 'restriction' => $restriction]);
    }

    public function notices(Request $request, FeedPage $pages): JsonResponse
    {
        return $this->page($request, $pages, DB::table('essential_account_notices')->where('user_id', $request->user()->id)->select('id', 'type', 'decision_id', 'created_at'), 'id', 'notices');
    }

    public function decisions(Request $request, FeedPage $pages, Appeals $appeals): JsonResponse
    {
        return $this->page($request, $pages, $appeals->decisions($request->user()->id)->select('decision.id', 'action', 'reason', 'created_at'), 'decision.id', 'decisions');
    }

    public function index(Request $request, FeedPage $pages, Appeals $appeals): JsonResponse
    {
        return $this->page($request, $pages, $appeals->owned($request->user()->id), 'appeal.id', 'appeals');
    }

    public function show(Request $request, Appeals $appeals, int $appeal): JsonResponse
    {
        $row = $appeals->owned($request->user()->id)->where('appeal.id', $appeal)->first();
        abort_if($row === null, 404);

        $row->explanation = Crypt::decryptString($row->explanation);

        return $this->json($row);
    }

    public function submit(Request $request, Appeals $appeals): JsonResponse
    {
        $input = $request->validate(['decision_id' => ['required', 'integer', 'min:1'], 'explanation' => ['required', 'string', 'min:10', 'max:2000']]);
        $id = $appeals->submit($request->user(), (int) $input['decision_id'], $input['explanation']);

        return $this->json(['id' => $id, 'status' => 'submitted'], 201);
    }

    private function page(Request $request, FeedPage $pages, Builder $query, string $column, string $scope): JsonResponse
    {
        $input = $request->validate(['per_page' => ['sometimes', 'integer', 'min:1', 'max:50'], 'cursor' => ['sometimes', 'required', 'string', 'max:1024']]);

        $page = $pages->read($query, $column, $request->user()->id, 'safety:'.$scope, (int) ($input['per_page'] ?? 25), $input['cursor'] ?? null);
        if ($scope === 'appeals') {
            $page['items']->each(fn ($row) => $row->explanation = Crypt::decryptString($row->explanation));
        }

        return $this->json($page);
    }

    private function json(mixed $value, int $status = 200): JsonResponse
    {
        return ApiResponse::success($value, $status)->header('Cache-Control', 'private, no-store');
    }
}
