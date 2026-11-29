<?php

namespace App\Http\Controllers;

use App\Http\Responses\ApiResponse;
use App\Modules\Communities\CommunityAccess;
use App\Modules\Communities\CommunityModeration;
use App\Modules\Communities\Rooms\RoomAccess;
use App\Modules\Communities\Rooms\RoomMessages;
use App\Modules\Safety\ReportUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class CommunityRoomController
{
    public function __construct(private RoomMessages $messages) {}

    public function rooms(Request $request, CommunityAccess $communities, RoomAccess $rooms): JsonResponse
    {
        $viewer = $request->user()->id;
        $community = (int) $request->route('community');
        $communities->requireVisible($viewer, $community, true);
        $result = $rooms->rooms($viewer)->where('community_id', $community)->orderBy('id')->get(['id', 'slug', 'name'])
            ->map(fn (object $room): array => [
                'id' => $room->id, 'slug' => $room->slug, 'name' => $room->name,
                'channel' => 'private-community.rooms.'.$room->id,
            ]);

        return $this->json($result);
    }

    public function history(Request $request): JsonResponse
    {
        $input = $request->validate([
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'cursor' => ['sometimes', 'required', 'string', 'max:1024'],
            'after_id' => ['sometimes', 'required', 'integer', 'min:0'],
        ]);
        if (isset($input['cursor'], $input['after_id'])) {
            throw ValidationException::withMessages(['cursor' => 'Choose an older-page cursor or an after_id.']);
        }

        [$community, $room] = $this->scope($request);

        return $this->json($this->messages->history(
            $request->user()->id, $community, $room, (int) ($input['per_page'] ?? 30), $input['cursor'] ?? null,
            isset($input['after_id']) ? (int) $input['after_id'] : null,
        ));
    }

    public function send(Request $request): JsonResponse
    {
        $input = $request->validate([
            'client_message_id' => ['required', 'uuid'],
            'body' => ['required', 'string', 'max:'.config('community_rooms.message_max')],
        ]);
        if (blank($input['body'])) {
            throw ValidationException::withMessages(['body' => 'Enter a message.']);
        }
        [$community, $room] = $this->scope($request);
        [$message, $status] = $this->messages->send($request->user(), $community, $room, strtolower($input['client_message_id']), $input['body']);

        return $this->json($message, $status);
    }

    public function delete(Request $request): Response
    {
        [$community, $room] = $this->scope($request);
        $this->messages->delete($request->user(), $community, $room, (int) $request->route('message'));

        return response()->noContent();
    }

    public function moderate(Request $request, CommunityModeration $moderation): Response
    {
        $input = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        [$community, $room] = $this->scope($request);
        $moderation->removeRoomMessage($request->user(), $community, $room, (int) $request->route('message'), $input['reason']);

        return response()->noContent();
    }

    public function report(Request $request): JsonResponse
    {
        $input = $request->validate(['reason' => ['required', 'string', Rule::in(ReportUser::REASONS)]]);
        [$community, $room] = $this->scope($request);
        $this->messages->report($request->user(), $community, $room, (int) $request->route('message'), $input['reason']);

        return $this->json(['received' => true], 202);
    }

    private function scope(Request $request): array
    {
        return [(int) $request->route('community'), (int) $request->route('room')];
    }

    private function json(mixed $data, int $status = 200): JsonResponse
    {
        return ApiResponse::success($data, $status)->header('Cache-Control', 'no-store');
    }
}
