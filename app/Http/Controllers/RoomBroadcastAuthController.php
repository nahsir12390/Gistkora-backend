<?php

namespace App\Http\Controllers;

use App\Modules\Communities\Rooms\RoomAccess;
use App\Modules\Realtime\ReverbChannelSigner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class RoomBroadcastAuthController
{
    public function __invoke(Request $request, RoomAccess $access, ReverbChannelSigner $signer): JsonResponse
    {
        $input = $request->validate([
            'socket_id' => ['required', 'string', ReverbChannelSigner::SOCKET_RULE],
            'channel_name' => ['required', 'string', 'regex:/\Aprivate-community\.rooms\.[1-9][0-9]{0,17}\z/'],
        ]);
        $room = substr($input['channel_name'], strlen('private-community.rooms.'));
        abort_unless($access->authorizeChannel($request->user(), $room), 403);

        return $signer->sign($request, 'community.rooms.{room}', $access->authorizeChannel(...), 'room_broadcast_unavailable');
    }
}
