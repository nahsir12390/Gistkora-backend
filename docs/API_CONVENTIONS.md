# API conventions

All product API routes are under `/api/v1`. Send `Accept: application/json` and set `Content-Type: application/json` for JSON request bodies. Laravel renders exceptions for the `/api` namespace as JSON regardless of the Accept header. Protected endpoints use `Authorization: Bearer <token>` with Sanctum.

## Responses

JSON success responses wrap the payload in `data`. Use the status appropriate to the operation, such as 200 for reads, 201 for creation and 204 with an empty body for successful no-content operations.

`GET /api/v1/health` is public and returns 200 with `{"data":{"status":"ok"}}`. This endpoint confirms application liveness without checking MySQL or other dependencies.

Error responses use the HTTP status and an `error` object with a stable machine-readable `code` and a human-readable `message`. Validation errors also include `fields`, a map from field names to arrays of messages.

```json
{
  "error": {
    "code": "validation_failed",
    "message": "The given data was invalid.",
    "fields": { "name": ["The name field is required."] }
  }
}
```

| HTTP status | Error code |
| --- | --- |
| 400 | `bad_request` |
| 401 | `unauthenticated` |
| 403 | `forbidden` |
| 404 | `not_found` |
| 405 | `method_not_allowed` |
| 409 | `conflict` |
| 422 | `validation_failed` for Laravel validation exceptions, otherwise `unprocessable_content` |
| 429 | `too_many_requests` |
| 500 | `internal_error` |
| 503 | `service_unavailable` |
| Other error statuses | `http_<status>` |

Clients should branch on status and code. Exception responses preserve protocol headers such as `Allow` and `Retry-After`. Server exception details stay out of the client response.

## Browser origins

Native Flutter clients do not need browser CORS permissions. For Flutter Web, set `CORS_ALLOWED_ORIGINS` to comma-separated origins, including scheme and port where applicable, then clear or rebuild the Laravel configuration cache. An empty list grants no cross-origin browser access. The policy covers `/api/v1/*`, accepts the Authorization header and uses no credentialed cookie requests.

## Authentication endpoints

| Method and path | Request and response |
| --- | --- |
| `POST /api/v1/auth/google` | Send a JSON object with `id_token`, the ID token obtained by Flutter through Google Sign-In. On success, HTTP 200 wraps `access_token`, `token_type` (`Bearer`) and `expires_at` (UTC ISO 8601) in `data`. |
| `GET /api/v1/me` | With a valid bearer token for an active account, HTTP 200 returns `id`, `name`, `email`, `profile.display_name` and the four status fields. |
| `GET /api/v1/me/status` | With a valid bearer token for an active account, HTTP 200 returns `account_status`, `onboarding_status`, `adult_eligibility_status` and the boolean `can_access_adult_features`. |
| `POST /api/v1/auth/logout` | With a valid bearer token, revokes the presented token and returns HTTP 204. Other sessions remain usable subject to account status. |

Configure the comma-separated `GOOGLE_CLIENT_IDS` with approved backend audiences. Use `GOOGLE_PRESENTER_CLIENT_IDS` for additional approved client IDs that may appear as `azp`. A presenter-only ID cannot be used as an audience. Flutter on Android uses the Web OAuth client as its server client ID and token audience. Allow the Android package and certificate client as a presenter. Direct ID-token verification uses public signing keys from Google. Clear or rebuild the configuration cache after changes. The backend verifies signature, issuer, audience, expiry, subject, verified email claim and presenter when present. Flutter must use HTTPS outside local development, keep bearer tokens in platform secure storage, and avoid logging either token type. Sessions expire after 30 days and require another Google sign-in. Google sign-in allows 10 requests per minute per IP. Protected account routes allow 120 requests per minute per account.

| HTTP | Authentication error code | Condition |
| --- | --- | --- |
| 401 | `invalid_google_token` | Google token signature or claims are invalid or expired. |
| 401 | `unauthenticated` | Sanctum bearer token is missing, expired, invalid or revoked. |
| 403 | `account_inactive` | A suspended account attempted Google sign-in. |
| 403 | `forbidden` | An account read or adult-only authorization check was denied. |
| 409 | `account_link_required` | A new Google subject presented an email already associated with an account. |
| 422 | `validation_failed` | The `id_token` field was missing or invalid as request input. |
| 429 | `too_many_requests` | The rate limit was reached. |
| 503 | `google_sign_in_unavailable` | Google client IDs are absent or verification keys are unavailable. |

## Profiles, interests and eligibility

All paths below begin with `/api/v1` and require bearer authentication. Owner-scoped endpoints and the interest catalog require an active account. Public profile and photo lookup additionally require verified adult eligibility for both viewer and owner. Private, incomplete, suspended and ineligible targets return `404` to eligible viewers.

| Method and path | Request and response |
| --- | --- |
| `GET /me/profile` | Returns the owner's profile fields, privacy settings, selected interests, photo metadata and completion flag. |
| `PATCH /me/profile` | Accepts any subset of `username`, `display_name`, `biography`, `visibility`, and `show_interests`. Returns the updated owner profile. |
| `GET /profiles/{username}` | Returns the allowed username, display name, biography and photo metadata. Interests appear if the owner enabled sharing. |
| `POST /me/profile/photo` | Multipart `photo` replaces the current photo and returns the updated owner profile. Accepts JPEG, PNG or WebP up to 2 MiB and 2048 pixels per side. Stores a re-encoded JPEG up to 512 pixels on the longest side and 65,535 bytes. |
| `GET /me/profile/photo` | Returns the owner's current photo as `image/jpeg`, or `404` if absent. |
| `GET /profiles/{username}/photo` | Returns a permitted public profile's photo as `image/jpeg`, or `404` if absent or hidden. |
| `DELETE /me/profile/photo` | Removes the current photo and returns `204`. |
| `GET /interests` | Returns the catalog ordered by name, with `id`, `slug` and `name` for each interest. |
| `PUT /me/interests` | Replaces the owner's selection. Send `interest_ids` as a list of up to 30 distinct existing IDs. Send `[]` to clear the selection. Returns the selected catalog entries. |
| `GET /me/onboarding` | Returns `profile_complete`, `onboarding_status` and `missing_required_fields`. |
| `GET /me/eligibility` | Returns the compatibility fields `status`, `minimum_age` and `can_access_adult_features`, plus `age_declaration`, `verification_status`, `declared_at`, `accepted_policy_version`, `current_policy_version` and named `capabilities`. |
| `PUT /me/eligibility/declaration` | Accepts boolean `is_at_least_18` and the server's current `policy_version` from the eligibility response. Returns the same eligibility payload. Same answer and version are idempotent. Stale version returns `409 age_policy_changed`. An adult claim after age rejection returns `409 age_review_required`. Limited to five calls per minute per account. |

Usernames are case-insensitive and stored lowercase. Use 3–24 ASCII letters, digits or underscores. Display names are at most 80 characters and biographies at most 500. Set the biography to `null` to clear it. Visibility is `private` or `public`. `show_interests` accepts a JSON boolean. Only username and display name are needed to complete the profile. Photo metadata contains `mime_type`, `width`, `height`, `size_bytes` and an authenticated relative `path`. Photo reads use `Cache-Control: no-store`, and uploads return `503 profile_photo_unavailable` if the image encoder is unavailable.

## Social graph

All routes are under `/api/v1` and require a bearer token for an active account. `{peer}` is a known user ID. New follows and requests require verified adult eligibility for both accounts. Follows require a complete public target with `allow_follows=true`. Requests require a target profile with `allow_connection_requests=true`, including private profiles. Accept, relationship status and owner relationship lists require verified adult eligibility. Cancel, reject, remove, unfollow and safety actions remain available to active accounts for cleanup.

| Method and path | Behavior |
| --- | --- |
| `PUT /users/{peer}/follow` | Creates the one-way follow. Repeating it returns `204` under the same access rules. |
| `DELETE /users/{peer}/follow` | Removes the caller's follow, returning `204`. |
| `GET /me/followers`, `GET /me/following` | Owner-only pages of items with `user_id`. |
| `PUT /users/{peer}/connection` | Starts or repeats the caller's request. Returns `200` with `data.connection` equal to `outgoing_pending` or `connected`. A crossed request returns `409 incoming_connection_request`. |
| `POST /users/{peer}/connection/accept` | Recipient explicitly accepts a pending request. Returns `204`. |
| `POST /users/{peer}/connection/reject` | Recipient removes a pending request. Returns `204`. |
| `POST /users/{peer}/connection/cancel` | Sender removes a pending request. Returns `204`. |
| `DELETE /users/{peer}/connection` | Either participant removes an accepted connection. Returns `204`. |
| `GET /me/connections` | Owner-only pages of `user_id`, `status` and request `direction` (`incoming` or `outgoing`). Filter with `status=pending` or `status=accepted` (default). |
| `PUT /users/{peer}/block` | Creates the caller's block, removes both follows and deletes the pair's connection or pending request. Returns `204`. |
| `DELETE /users/{peer}/block` | Removes only the caller's block. Returns `204`. |
| `GET /me/blocks` | Owner-only cursor pages of blocked `user_id` values. Available regardless of the caller's adult eligibility. |
| `GET /users/{peer}/relationship` | Returns `following`, `followed_by` and `connection` (`none`, `incoming_pending`, `outgoing_pending`, or `connected`). A private target requires an existing edge. |

Lists return `data.items`, `data.next_cursor` and `data.previous_cursor`. Use `per_page` from 1 to 50 (default 20) and send the returned `cursor` with the same list and filters. Lists omit inactive, ineligible and blocked peers. Self-mutations return a `422` validation error. Blocked, unavailable, and unauthorized relationship targets and profile lookups use a generic `404` wherever target disclosure is unnecessary. Block and unblock responses do not reveal a reciprocal block.

The eligibility and blocked-peer filters apply to followers, following and connections. The block management list includes all current blocks by the caller so they can undo them. Owner profile reads and updates also support the JSON booleans `is_discoverable`, `allow_follows` and `allow_connection_requests`. General discoverability is a stored preference for future use. A cooldown returns `429 connection_request_cooldown` with `Retry-After` in seconds and a generic message. It does not identify which event triggered the limit.

## Dating drafts and consent

The dating status response exposes independent `discovery_available` and `matching_available` capabilities. Each combines its feature switch with account and profile readiness. Authenticated match participants can end their existing match with `DELETE /api/v1/me/dating/matches/{match}` even when their eligibility or feature availability changes. The endpoint returns `204` for repeat deletion and preserves any accepted social connection. `GET /api/v1/me/dating/matches/manage` provides a cursor-paginated list of owned active match IDs and match dates for this purpose. It omits peer information and remains available when matching is disabled.

`GET /api/v1/me/dating/profile` exposes a nullable `photo_path`. Use `POST /api/v1/me/dating/photo` with a multipart `photo` file to add or replace it, and `DELETE` on the same path to remove it. Mutations return `204`. Images are normalized to JPEG and require an authenticated request. Candidate cards expose a nullable protected photo path within discovery. Discovery paths require current discovery visibility. Likes and matches include separate authenticated photo paths at /api/v1/me/dating/{likes|matches}/{candidate}/photo. The read requires a viewer-owned active outgoing like or mutual match, respectively, as well as current dating visibility and eligibility. Image requests have a dedicated throttle.

For a currently visible candidate, `POST /api/v1/dating/discover/{candidate}/report` accepts a safety `reason`, and `PUT /api/v1/dating/discover/{candidate}/block` blocks the corresponding account. Both resolve the dating profile ID server-side. Responses contain no social account ID.

All routes below are under `/api/v1/me/dating`, require an active account and use the existing account rate limit. Reads and edits are scoped to the bearer account. Responses use the usual JSON envelope, with `204` for deletion.

| Method and path | Behavior |
| --- | --- |
| `GET /status` | Returns participation, visibility, completion, missing fields and future discovery readiness. |
| `PUT /participation` | Accepts boolean `opted_in`. Opt-in requires verified eligibility. Opt-out forces hidden visibility and preserves the draft. |
| `PUT /pause` | Accepts boolean `paused`. Requires opt-in. Resuming requires verified eligibility. |
| `GET /profile`, `PATCH /profile` | Reads or edits `biography` (up to 500 characters), `dating_intention_id` and `visibility`. Completing the profile requires a biography and intention. Discoverable visibility requires opt-in and verified eligibility. |
| `DELETE /profile` | Deletes the owner's dating profile, preferences and preference interests. Returns `204`. |
| `GET /preferences`, `PUT /preferences` | Reads or replaces preferences. Optional paired `min_age` and `max_age` are between 18 and 120. Optional `location_preference` is a broad place label up to 80 characters. Also accepts optional `dating_intention_id` and up to 30 distinct catalog `interest_ids`. An empty object clears preferences. |
| `GET /intentions` | Returns the starter intention catalog with ID, name and slug. |

A draft starts `opted_out` and `hidden`. Explicit opt-in sets `active` while preserving hidden visibility. Pause sets `paused` and preserves the independent visibility setting. Opt-out resets visibility to `hidden`, so opting back in requires choosing visibility again. `409 dating_opt_in_required` applies when opt-in is needed to enable visibility or change pause state. Phase 5A provides no public dating read or discovery endpoint.

## Safety and versioned age declarations

Flutter displays “Are you 18 years or older?” using the current policy version before submitting the declaration. `age_declaration` is `unknown`, `self_declared_adult` or `underage`. Independently evaluated status is `unverified`, `review_required` or `verified_adult`. The eligibility response is owner-only. `adult_matching` and `private_chat` remain false. `dating_discovery` also remains false while the discovery flag is off. If the flag is approved later, this capability indicates baseline adult eligibility. Check owner discovery settings for full readiness.

Age-restricted active accounts retain status, eligibility, logout, reports and block management. Ordinary profile, social and dating routes return `403` for these accounts. Clients cannot set account, moderation or verification status or submit actions on behalf of another user.

`POST /api/v1/me/reports` accepts `target_user_id` and a reason of `harassment`, `suspected_underage`, `impersonation`, `spam` or `safety_other`. It returns `202` with `data.received: true` for accepted submissions, duplicates and unavailable target IDs. Self-reports are rejected. Reporting a blocked or suspended account is a safety action and grants no access to it. There are no report read or moderation endpoints. Limited to ten calls per minute per account.

## Phase 6A discovery

`GET /api/v1/dating/discover` and `GET /api/v1/dating/discover/{candidate}` are authenticated and return `404` while disabled. When enabled, incomplete or ineligible requesters receive `403`, and unavailable detail targets receive `404`. The list returns `data.items` and `data.next_cursor`. Each item contains a dating profile `id` and `intention` with `slug` and `name`. `GET /api/v1/me/dating/discovery-settings` returns the existing owner status contract plus `discovery_available`. [Discovery contracts and limits](DATING_DISCOVERY_DESIGN.md)

## Phase 6B matching

The independently gated interaction routes handle like, pass and withdrawal. The owner routes list outgoing likes, list active matches and end a match. All use the existing response envelope and field error conventions. The default matching flag is off. [Matching API contracts](DATING_MATCHING_DESIGN.md#api-and-flags)

## Phase 7 personal feed

All routes below are under `/api/v1` and require a verified adult bearer account. Hidden resources use a generic `404`. JSON responses use the usual envelope. Lists return `data.items` and `data.next_cursor`.

| Method and path | Contract |
| --- | --- |
| `GET /feed` | Chronological feed. Optional `scope=following`, `per_page` and `cursor`. |
| `GET /me/posts`, `GET /profiles/{username}/posts` | Owner timeline or posts visible under the published profile and post rules. Accept page size and cursor. |
| `POST /posts` | Accepts `body`, `visibility` (public, connections or private), and optional multipart `images[]`. Returns `201` with the post. |
| `GET /posts/{post}`, `PATCH /posts/{post}` | Read a visible post or update an owned post. Updates accept `body`, `visibility` and optional `replace_images`. To send replacement files from Flutter, use multipart POST with `_method=PATCH`, `replace_images=1` and `images[]`. An empty replacement clears images. |
| `DELETE /posts/{post}` | Owner-only soft deletion with `204`. |
| `GET /posts/{post}/media/{media}` | Authenticated JPEG stream. |
| `POST /posts/{post}/like`, `DELETE /posts/{post}/like` | Idempotent and returns `data.liked` and `data.like_count`. |
| `GET /posts/{post}/comments` | Visible flat comments, newest first, with cursor pagination. |
| `POST /posts/{post}/comments`, `PATCH /comments/{comment}` | Accepts `body`, returns `post_id`, `comment` and `comment_count`. Creation returns `201`. |
| `DELETE /comments/{comment}` | Owner-only soft deletion, returns `post_id`, null `comment` and the current visible count. |
| `POST /posts/{post}/report`, `POST /comments/{comment}/report` | Confidential `reason` submission using existing report categories. Returns `202` with `data.received`. |

[Visibility, storage, limits and pagination](SOCIAL_FEED_DESIGN.md)

## Phase 8A communities

Community endpoints use the existing JSON envelope and account-bound cursors. Owner, member and moderator permissions apply to the community identified in the route. Community post paths inherit Phase 7 response contracts under `/communities/{community}` and omit personal visibility controls. Unavailable content returns a generic `404`. [Community API contracts](COMMUNITIES_DESIGN.md#api)

## Phase 8B room discussions

The gated room API requires current membership and verified adult eligibility. Older history uses an opaque cursor, reconnect uses `after_id`, and text submissions carry a client UUID. The private channel signer returns the Pusher-compatible top-level auth object. Other JSON routes use the normal envelope. [Room API and Flutter reconnect contract](COMMUNITY_ROOMS_DESIGN.md#api)

## Phase 9A private messaging

The messaging flag gates inbox, conversation, message, receipt, preference, report and channel authorization routes. Ordinary access requires a current accepted social connection and verified, unblocked participants. Reports preserve a restricted recipient path. The shared JSON envelope applies except for the Pusher-compatible signing response. [Messaging API contracts](PRIVATE_MESSAGING_DESIGN.md#api-contracts)


## Phase 9B

All paths below are under `/api/v1` and require Sanctum. JSON uses the standard success/error envelopes. Audio playback is binary and no-store.

| Methods | Paths |
| --- | --- |
| POST | `/conversations/{conversation}/messages/voice` (multipart `client_message_id`, `audio`) |
| GET | `/conversations/{conversation}/messages/{message}/audio` (authorized Range on local storage) |
| GET, POST | `/me/devices` (POST accepts `device_id`, `platform`, `registration_token`) |
| DELETE | `/me/devices/{device}` |
| GET | `/me/notifications` (`per_page` 1–50, opaque `cursor`), `/me/notifications/unread-count`, `/me/notifications/{notification}` |
| PUT | `/me/notifications/{notification}/read`, `/me/notifications/read-all` |
| GET, PUT | `/me/notification-preferences` (partial boolean update) |

Notifications return `id`, `category`, `path`, `read_at` and `created_at`. Unread count returns `count`. Mark-all returns `updated`. Device listing returns only the installation UUID, platform and last activity. See [Flutter voice handling](VOICE_NOTES_DESIGN.md) and [device integration](NOTIFICATIONS_DESIGN.md).


## Phase 10A

Filament serves a separate session-authenticated web panel under `/admin`. The `/api/v1` authentication contract is unchanged. The interest catalog omits deactivated interests, and mobile updates reject new selections of inactive interests. Existing selections remain until removed.


## Phase 10B

The authenticated `/api/v1/me/safety` contract covers status, essential notices, appealable decisions, appeals and eligible submissions. Managed suspended accounts use a safety-only token. See [Appeals and mobile safety contract](APPEALS_DESIGN.md) for response schemas and error codes.

Community responses expose boolean `activity_restricted`. New activity in read-only communities returns `403 community_activity_restricted`. Authorized reads, reporting, leaving and removing existing content remain available.

## Grouped Activity inbox

Authenticated clients can request `GET /api/v1/me/notifications?view=activity&filter=all`. Filters are `all`, `connections`, `dating`, and `games`. The server groups currently visible text and voice notices by conversation before pagination. Game invitations remain individual rows. Each row returns its existing notice ID and destination plus `activity_kind`, optional `actor_name`, `activity_count`, and `unread_count`. Cursors are bound to the account and filter. The ungrouped response remains available to existing clients.

The group ID is the most recent visible notice ID. Opening it uses the existing authorized notice route, and reading the chat clears eligible message notices through the acknowledged message. The bell counts unread notices, while Activity shows the count for each group. Sender names are included only in authenticated Activity results, using existing chat name permissions and public names for connection notices. Individual notification lookup and Firebase payloads retain their existing formats. No message bodies or hidden game state are added.

## Chat search and inline game invitations

The personal conversations endpoint accepts an optional search string of up to 80 characters. It searches only authorized conversations in the selected Inbox or Archived view. Display names are searched case-insensitively. An @ prefix searches public usernames only. Cursor tokens are bound to the normalized search string, archive state, and account. The optional peer_photo_path points to the existing authorized public-profile photo route. The client falls back to initials.

Visible chat history can include game_invitation metadata on a pending invitation attached to the current accepted connection. It carries the invitation ID, revision, round, and the account's inviter role. Inline accept, decline, and cancel use the existing game actions endpoint. The server still checks current connection, participant role, revision, and game status. Hidden answers and game state are excluded from chat history.

## Discover profile context

The authorized people directory returns a public biography excerpt and a protected photo path where available. Shared interests are the intersection of the viewer's selected interests and the other profile's publicly shared active interests, capped at three names. Each result includes its current connection state and whether the account accepts requests. Discover actions use the existing connection and chat endpoints, which recheck eligibility, blocking, cooldowns, and mutual connection status. No migration is required.

## Optional private onboarding goals

The authenticated owner profile response includes `onboarding_goals`. A null value means the optional prompt has not been answered. An empty list means skipped or cleared. PATCH /api/v1/me/profile accepts a unique list containing any of `friends`, `romance`, `gists`, `communities`, and `exploring`. Leaving the field out preserves the current choices. Goals are excluded from public profiles and Discover, and a goals-only update leaves account status, eligibility, and Dating consent independent.

## Live Home and new gist alerts

Home re-fetches its authorized personal feed on an in-app notification signal or foreground push, with a foreground polling fallback. It merges new gists by ID and offers a new-gist button when the reader has scrolled. Notifications are generated after a new personal post commits. Public gists can notify followers and accepted connections. Connections-only gists can notify accepted connections. Private and community gists are excluded from this fan-out. Duplicate publication retries do not enqueue another fan-out. Current post visibility, relationship, blocking and notification preferences are checked again before delivery.

The existing push-notifications queue handles the fan-out and Firebase delivery. The Android system payload stays generic and includes only the notice identifier needed for authorized routing. The first eligible Home visit can offer Android notification opt-in. People who skip or deny permission can change their choice in Activity.

### Connection introductions

`PUT /api/v1/users/{peer}/connection` accepts an optional plain-text `introduction` of up to 240 characters. It is stored only on the first successful request. Repeated submissions preserve the original text. The endpoint is limited to ten attempts per minute per account, in addition to the existing pair cooldown.

`GET /api/v1/me/connections?status=pending` includes `introduction` and `request_id` on pending rows with a note. The note is visible to both participants in this authenticated, non-cacheable list and is omitted from notification payloads. Accepting the request clears the note. Declining, cancelling, or blocking removes the pending row. Chat still requires an accepted connection and the existing messaging authorization checks.

A recipient can submit `POST /api/v1/users/{peer}/connection/report` with the pending `request_id` and an existing account report `reason`. Success returns 204. The report is limited to ten attempts per minute per account, and duplicate submissions preserve the original evidence. An encrypted copy is retained in the moderation report after the request ends and can be viewed through the case-scoped, audited evidence workflow.

### Randomized chat prompts

Truth or Dare and Guess My Answer still run for three rounds. New games draw from shuffled server-side decks scoped to the accepted connection and game kind. Each prompt type cycles through its own catalog before reshuffling. Rematches carry unused cards forward. Both players see the same prompt, and games created before the change retain their original round mapping. Guess My Answer still reveals both submissions only after both players lock in.

The topic endpoint exposes 63 curated prompts across its existing seven categories. Original topic IDs remain stable, and the mobile picker shuffles each category independently.
