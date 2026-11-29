# Community discussion rooms

## Lifecycle and access

An approved community gets one default text room, **General**, with the slug `general`. The migration backfills active communities and operator approval or restoration ensures the room exists. Room slugs are unique per community, so additional rooms can be added later. Suspended communities and closed rooms deny normal reads, writes and channel authorization. Message history lives in its own tables and stays out of personal feeds and community post timelines.

Current active membership and an independently verified adult account are required even for rooms in public communities. The existing community block and owner eligibility rules apply. REST history additionally filters message authors for current eligibility and blocks in either direction. Ineligible or removed participants cannot read or post. Leaving a room means unsubscribing in the client. Leaving or being removed from the community revokes room authorization.

## Private WebSockets and revocation

Laravel Reverb carries only an empty `room.changed` invalidation event on the room's private channel. It carries no message body, message ID, account ID, or presence list. Client-originated WebSocket events are disabled. Each content read uses the authenticated REST API, which verifies current membership, status, and blocks against MariaDB.

An already authorized shared subscription can remain open after removal, suspension or a block. It may observe generic activity timing until disconnected, but cannot get message content over WebSockets or through revoked REST access. Previously downloaded data cannot be recalled. Clients should unsubscribe and clear local history on authorization failures and recheck membership on foregrounding. Before rollout, approve whether activity timing is acceptable or require channel rotation or recipient-specific signaling.

## Persistence and reconnect

The client supplies a UUID with each text message. The server serializes submissions under the existing community and account locks, persists first, and dispatches one hint after commit. The room/author/UUID key makes identical retries return the original message. Different text or a deleted message with the same key returns `409 room_message_id_conflict`. IDs give deterministic per-room ordering. Hints are best effort and can be missed or duplicated. An outage in the hint transport does not invalidate a committed message.

Load recent messages newest first; use the encrypted `next_cursor` for older pages. On reconnect and after a hint, request `after_id` with the last confirmed visible ID, merge by message ID, and follow `next_after_id` while `has_more` is true. Also refresh the displayed history window after hints or resume to reconcile deletions and newly hidden authors. The forward cursor returns new visible rows and carries no deletion tombstones. Flutter should coalesce burst hints and cancel recovery when it leaves the room.

## API

All room endpoints are under `/api/v1`, use Sanctum, and return `404` when disabled. `{community}`, `{room}` and `{message}` are scoped numeric IDs.

| Method and path | Contract |
| --- | --- |
| `GET /communities/{community}/rooms` | Returns IDs, names, slugs and private channel names available to the member. |
| `GET /communities/{community}/rooms/{room}/messages` | Accepts `per_page` from 1 to 50, default 30. Older pages return `items` and `next_cursor`. Forward pages accept `after_id` and return `items`, `next_after_id` and `has_more`. Send only one cursor type at a time. |
| `POST /communities/{community}/rooms/{room}/messages` | Accepts `body` and `client_message_id`. Returns `201` for new messages or `200` for identical retries. Message fields are ID, author ID, body and timestamp. |
| `DELETE /communities/{community}/rooms/{room}/messages/{message}` | Author soft-deletes their own message. Returns `204`. |
| `POST /communities/{community}/rooms/{room}/messages/{message}/moderate` | Scoped owner or moderator soft-deletes a message and records actor, target, reason and time. Moderators cannot remove owner or fellow moderator messages. Requires `reason`. |
| `POST /communities/{community}/rooms/{room}/messages/{message}/report` | Confidential Safety category report with duplicate suppression. Returns `202`. Reports do not trigger automatic suspension. |
| `POST /community-rooms/broadcasting/auth` | Validates the socket and exact private room channel and returns the top-level Pusher-compatible signed auth object. |

Message writes share 20 requests per minute per account. Channel authorization permits 30 per minute. Reports share the existing 10-per-minute Safety limit. Message length defaults to 1,000 characters. No media or presence payloads are accepted.

## Local Reverb setup and rollout

Composer installs Laravel Reverb. The repository supplies `config/reverb.php` and `config/broadcasting.php`. Ordinary runtime keeps `COMMUNITY_ROOMS_ENABLED=false`. For an explicitly approved local session, configure the ignored environment and keep dating flags off. [Laravel Reverb documentation](https://laravel.com/docs/12.x/reverb)

1. Set local-only `REVERB_APP_ID`, `REVERB_APP_KEY`, and a generated `REVERB_APP_SECRET`. Configure `REVERB_HOST`, `REVERB_PORT`, `REVERB_SCHEME` for Laravel's publisher and `REVERB_SERVER_HOST`, `REVERB_SERVER_PORT` for the listener. The default listener binds to loopback port 8080. Set approved origin hostnames in `REVERB_ALLOWED_ORIGINS`.
2. Set `BROADCAST_CONNECTION=reverb`, `QUEUE_CONNECTION=database` and `COMMUNITY_ROOMS_ENABLED=true` only for that approved session. Clear Laravel's configuration cache using `php artisan config:clear`.
3. Run `php artisan reverb:start` and `php artisan queue:work database --queue=community-rooms` as local processes, alongside the Laravel API. Stop them after testing and restore the room flag.
4. Flutter connects with the app key, WebSocket host and port, and an approved Origin when required. Its Pusher-compatible authorizer posts the exact channel name and socket ID to the auth route with the Sanctum bearer token. Configure the JSON accept header. The app secret remains server-side. Use TLS for API and sockets outside loopback.

Reverb defaults to a bounded connection count and 10 subscriptions per connection. Before rollout, test Flutter client compatibility and TLS, choose approved origins and size limits, supervise the worker and server, monitor queue lag and dropped hints, measure hot-room writes, and approve moderation access, message retention, and user deletion handling. The local loopback smoke test verified private subscription, client event rejection and an empty server hint.
