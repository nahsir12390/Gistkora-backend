<?php

namespace App\Http\Controllers;

use App\Http\Responses\ApiResponse;
use App\Models\User;
use App\Modules\Identity\EligibilityPolicy;
use App\Modules\Safety\ReportUser;
use App\Modules\SocialGraph\SocialGraph;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class SocialGraphController
{
    public function __construct(private SocialGraph $graph) {}

    public function follow(Request $request, User $peer): Response
    {
        $this->graph->follow($request->user(), $peer->id);

        return response()->noContent();
    }

    public function unfollow(Request $request, User $peer): Response
    {
        $this->graph->unfollow($request->user(), $peer->id);

        return response()->noContent();
    }

    public function summary(Request $request): JsonResponse
    {
        $id = $request->user()->id;

        return ApiResponse::success([
            'followers' => $this->graph->follows($id, true)->reorder()->count(),
            'following' => $this->graph->follows($id, false)->reorder()->count(),
            'connections' => $this->graph->connections($id, 'accepted')->reorder()->count(),
            'incoming_requests' => $this->graph->connections($id, 'pending')->where('edges.requester_id', '!=', $id)->reorder()->count(),
        ])->header('Cache-Control', 'no-store');
    }

    public function followers(Request $request): JsonResponse
    {
        return $this->followList($request, true);
    }

    public function following(Request $request): JsonResponse
    {
        return $this->followList($request, false);
    }

    public function connections(Request $request): JsonResponse
    {
        $input = $request->validate(['status' => ['sometimes', 'in:pending,accepted']]);
        $status = $input['status'] ?? 'accepted';
        $userId = $request->user()->id;

        return $this->paginate($request, $this->graph->connections($userId, $status), 'connection_id', fn (object $row) => [
            'user_id' => $row->user_id,
            'status' => $status,
            'direction' => $row->requester_id === $userId ? 'outgoing' : 'incoming',
            ...($status === 'pending' && $row->introduction !== null ? [
                'introduction' => $row->introduction,
                'request_id' => $row->connection_id,
            ] : []),
        ]);
    }

    public function requestConnection(Request $request, User $peer): JsonResponse
    {
        $input = $request->validate(['introduction' => ['nullable', 'string', 'max:240']]);

        return ApiResponse::success(['connection' => $this->graph->requestConnection($request->user(), $peer->id, $input['introduction'] ?? null)])
            ->header('Cache-Control', 'no-store');
    }

    public function reportIntroduction(Request $request, User $peer): Response
    {
        $input = $request->validate([
            'request_id' => ['required', 'integer', 'min:1'],
            'reason' => ['required', \Illuminate\Validation\Rule::in(ReportUser::REASONS)],
        ]);
        $this->graph->reportIntroduction($request->user(), $peer->id, (int) $input['request_id'], $input['reason']);

        return response()->noContent();
    }

    public function respondToConnection(Request $request, User $peer, string $action): Response
    {
        $this->graph->respondToConnection($request->user(), $peer->id, $action);

        return response()->noContent();
    }

    public function removeConnection(Request $request, User $peer): Response
    {
        $this->graph->respondToConnection($request->user(), $peer->id, 'remove');

        return response()->noContent();
    }

    public function block(Request $request, User $peer): Response
    {
        $this->graph->block($request->user(), $peer->id);

        return response()->noContent();
    }

    public function unblock(Request $request, User $peer): Response
    {
        $this->graph->unblock($request->user(), $peer->id);

        return response()->noContent();
    }

    public function blocks(Request $request): JsonResponse
    {
        return $this->paginate($request, $this->graph->blocks($request->user()->id), 'blocked_id', fn (object $row) => [
            'user_id' => $row->blocked_id,
        ]);
    }

    public function status(Request $request, User $peer): JsonResponse
    {
        abort_if($request->user()->id === $peer->id, 404);

        return ApiResponse::success($this->graph->status($request->user(), $peer))->header('Cache-Control', 'no-store');
    }

    private function followList(Request $request, bool $followers): JsonResponse
    {
        return $this->paginate($request, $this->graph->follows($request->user()->id, $followers), 'user_id', fn (object $row) => [
            'user_id' => $row->user_id,
        ]);
    }

    private function paginate(Request $request, Builder $query, string $cursorColumn, Closure $serialize): JsonResponse
    {
        $input = $request->validate([
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'cursor' => ['sometimes', 'required', 'string', 'max:512'],
        ]);
        $cursor = null;
        if (isset($input['cursor'])) {
            $decoded = base64_decode(strtr($input['cursor'], '-_', '+/'), true);
            $parts = json_decode($decoded ?: '', true);
            $position = $parts[$cursorColumn] ?? null;
            $forward = $parts['_pointsToNextItems'] ?? null;
            if (! is_int($position) || $position < 1 || ! is_bool($forward)) {
                throw ValidationException::withMessages(['cursor' => 'The cursor is invalid for this list.']);
            }
            $cursor = new Cursor([$cursorColumn => $position], $forward);
        }

        $page = $query->cursorPaginate((int) ($input['per_page'] ?? 20), cursor: $cursor);

        $items = $page->getCollection()->map($serialize);
        if (! $request->routeIs('safety.*') && ! $request->is('api/v1/me/blocks')) {
            $profiles = EligibilityPolicy::filterAdultAccounts(DB::table('user_profiles as profile')
                ->join('users', 'users.id', '=', 'profile.user_id')
                ->whereIn('profile.user_id', $items->pluck('user_id'))
                ->where('profile.visibility', 'public')->whereNotNull('profile.display_name')->whereNotNull('profile.username'))
                ->get(['profile.user_id', 'profile.username', 'profile.display_name'])->keyBy('user_id');
            $items = $items->map(fn (array $item) => $item + (array) $profiles->get($item['user_id']));
        }

        return ApiResponse::success([
            'items' => $items->all(),
            'next_cursor' => $page->nextCursor()?->encode(),
            'previous_cursor' => $page->previousCursor()?->encode(),
        ])->header('Cache-Control', 'no-store');
    }
}
