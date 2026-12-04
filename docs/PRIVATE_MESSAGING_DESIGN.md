# Private messaging

## Conversation and message lifecycle

A canonical account pair owns one conversation and two immutable participant rows. A live accepted social connection, active verified adults on both sides, and no blocks are required. Dating matches, followers and community membership do not grant access. Conversation status is derived from the current relationship, rather than copied onto a row that could drift. Blocking or removing the connection hides the inbox entry and history and prevents writes and receipts. Unblocking does not recreate a connection. The approved Phase 11E policy restores retained history after both users have a newly accepted social connection and satisfy current access rules.

Message creation and social changes take the same ordered account locks, so sends serialize with blocks and connection removal. MariaDB assigns an increasing message ID. The sender supplies a client UUID scoped to sender and conversation. An identical retry returns the stored message. A same-key changed payload or deleted message returns `409 private_message_id_conflict`. A new text message updates the last-message pointer in the same transaction. The sender can soft-delete their message. REST then returns a tombstone with no text. Editing and additional media types are outside Phase 9A.

## Receipts, inbox and offline behavior

- **Sent** means Laravel persisted the message. **Delivered** and **read** come from explicit recipient acknowledgments of an incoming message in that conversation. Reading also advances delivery. Reordering and duplicate acknowledgments cannot lower either pointer. All devices on an account share the highest acknowledged positions.
- Archive and mute are participant preferences. Archive filters the owner's default inbox and stays set when a new message arrives. Mute is stored for UI or future notification policy. It does not affect delivery or access.
- The inbox is ordered by last message ID then conversation ID, using encrypted cursors scoped to viewer and archive filter. Active conversations can move to page one between reads. History has older-message cursors and ascending `after_id` recovery. Merge message data by server ID and preserve unsent UUIDs across restarts.
- After a hint, reconnect or foregrounding, refresh the inbox and the displayed history window. Then fetch `after_id` pages to recover new messages. The forward cursor does not track deletion of older rows. A refreshed window returns tombstones. On `401`, reauthenticate before retrying. On `403` or `404`, discard the inaccessible local conversation content and stop retries. When an inbox entry disappears, verify access through its detail endpoint before clearing local data. Flutter integration and offline cache protection remain to be validated.

## Broadcasting and safety

The versioned Reverb signer accepts only the authenticated user's `private-messaging.users.{userId}` channel. There are no conversation-specific channels. After the transaction commits, the backend queues one empty `messaging.changed` hint on the `private-messaging` queue for affected accounts. Internal reasons distinguish message persistence, conversation changes, receipt changes, removal and connection access changes. They do not leave the server. Clients use authorized REST for content and receipts. A stale socket can observe generic timing but receives no identifiers or content from queued hints. Reverb client-originated events remain disabled. Hints are best effort; they can be duplicated or lost.

Typing is deferred until ephemeral delivery can enforce current pair authorization without leaking activity on stale sockets. The API exposes no typing endpoint.

Active former recipients can still file a confidential category report for a retained incoming message after revocation. The endpoint returns the same `202` acknowledgment for missing, foreign and duplicate targets. Reports reveal no message content or reporter identity and trigger no automatic suspension. A staff access and review workflow must be approved separately. Messages are **not end-to-end encrypted**. Use TLS and approve database, backup and staff-access controls before rollout. There is no timed retention job. Existing account deletion cascades apply to conversation and report data. Approve retention and evidence-preservation exceptions before enabling deletion workflows.

## API contracts

All routes use `/api/v1`, Sanctum and the messaging feature flag. Ordinary access requires the verified adult gate. Safety reports use the active-account safety gate and restricted recipient check. Default page size is 30, with a maximum of 50.

Text defaults to 2,000 characters through `PRIVATE_MESSAGE_TEXT_MAX`. Mutations share 40 requests per minute per account, channel authorization allows 30, and reports share the Safety budget of 10. The existing account limit also applies.

| Method and path | Contract |
| --- | --- |
| `GET /me/conversations` | Cursor inbox. Optional `archived=1` shows archived conversations. Items include peer, last message, unread count, preferences and receipt positions. |
| `POST /conversations` | Accepts `peer_id`. Returns a conversation summary, with `201` for creation or `200` for an existing conversation. |
| `GET /conversations/{conversation}` | Returns one current authorized summary. |
| `GET /conversations/{conversation}/messages` | Accepts an older-page `cursor` or an `after_id` for forward recovery. Returns `items` with `next_cursor` or `next_after_id` and `has_more`. |
| `POST /conversations/{conversation}/messages` | Accepts `client_message_id`, `body` and optional `type=text`. Returns the message and conversation ID with `201` or `200` on an identical retry. |
| `DELETE /conversations/{conversation}/messages/{message}` | Sender soft-deletes an owned message. Returns `204`. |
| `PUT /conversations/{conversation}/delivered`, `PUT /conversations/{conversation}/read` | Accepts an incoming `message_id` and returns the caller's updated receipt positions. |
| `PUT /conversations/{conversation}/archive`, `PUT /conversations/{conversation}/mute` | Accepts a JSON boolean `archived` or `muted`, respectively. Returns the new value. |
| `POST /conversations/{conversation}/messages/{message}/report` | Accepts an existing Safety category as `reason`. Returns generic acknowledgment. |
| `POST /messaging/broadcasting/auth` | Accepts Pusher-compatible `socket_id` and `channel_name`. The response is the top-level signed auth object. |

## Storage and local integration

Participant rows are indexed for owner and archive-filtered inbox queries. Message IDs, sender and deletion indexes support history and unread counts. Unread counts are derived on read from recipient watermarks and non-deleted incoming rows, avoiding a separate counter to reconcile. Last-message and receipt IDs are maintained in locked application transactions. If repairing a conversation, recompute its last-message ID from retained rows and validate receipts against incoming messages in that conversation.

Keep `PRIVATE_MESSAGING_ENABLED=false` outside approved environments. An isolated Flutter session should configure existing Reverb credentials and TLS, set the flag only for that environment, and run a database worker for the `private-messaging` queue. Flutter uses the public Reverb key and its own bearer token, while the signing secret stays on the server. Verify connection revocation, retained history restoration, staff report access, client reconciliation and queue behavior before Phase 9B. Voice notes and push notifications need separate approval.


## Phase 9B

Voice reuses the existing pair lock, message IDs, receipt watermarks, reporting and conversation authorization. Message deletion blocks playback while retaining referenced media for moderation policy review. See [voice notes](VOICE_NOTES_DESIGN.md) and [notifications](NOTIFICATIONS_DESIGN.md).

An authorized participant receives the other participant's ordinary display name in chat summaries, including for private profiles. The API returns no other profile fields through this exception. Blocking, connection removal, or lost eligibility hide the conversation through the existing access query.

## Replies to individual messages

The text send endpoint accepts an optional integer `reply_to_message_id`. The target must be an accessible, undeleted message in the same conversation. Retries must reuse the same target and client message ID. Voice messages can be quoted while voice notes are enabled. Reply sends in this release are text.

Send and history responses include `reply_to` for replies. The quote contains the message ID, type, sender ID and a preview of up to 140 characters for text. If the original is deleted, the quote becomes unavailable and the sender and preview are withheld. Quotes are resolved from current authorized records at read time.

## Delete chat for me

`DELETE /api/v1/conversations/{conversation}` returns 204 for an authorized participant. Send the displayed `last_message_id` as `through_message_id`, or 0 for an empty chat. The per-participant marker hides messages up to that point, including their reply excerpts, voice playback, unread counts, and notices. Repeating the same request leaves messages received after confirmation visible. The chat leaves the inbox when nothing remains. The other participant retains their history, and moderation evidence stays available under the existing reporting rules.
