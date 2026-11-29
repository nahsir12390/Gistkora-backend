# Dating interactions and mutual matching

## Lifecycle

| Action | Effect |
| --- | --- |
| Like | Records the caller's outgoing interest. Repeating an active like returns the current result. When a reverse like is active, the second like creates one mutual match. |
| Pass | Suppresses the candidate for the caller for a configurable window. The development default is seven days. A retry within the window preserves its expiry. A pass may replace an unmatched like. The candidate becomes eligible again after the window if the other discovery rules still pass. |
| Withdraw | Ends the caller's unmatched like. Repeating the withdrawal has no additional effect. It does not remove the other user's like or an existing pass. |
| Unmatch | Either participant can end a visible match. It ends current interests in both directions. The pair is excluded from discovery and rematching until a future policy changes that behavior. |
| Block | Immediately terminates an active match and ends active interactions in both directions, even while matching is disabled. Unblocking does not restore those records. A pair without past matches can start fresh after unblocking if eligible. |

Pause, opt-out, hiding, suspension and loss of eligibility make the pair unavailable for reads and actions. Pause and opt-out preserve the match and interests. They can reappear when both participants are eligible and choose to become discoverable again. Opt-out resets visibility to hidden through the existing consent service. Withdrawal and unmatch require visible eligible accounts. Unmatching remains possible after intention preferences change. Status-based retries are idempotent while the relevant state remains current.

## Authorization and privacy

Both users must be active, independently verified and discovery-ready. Like and pass also enforce mutual intention compatibility. Self-interactions and blocked pairs are rejected. Discovery excludes the caller's active likes and unexpired passes and every pair with a retained match record, active or terminated. Reverse likes stay private until mutual interest creates a match. Owner lists show only current outgoing unmatched likes or the owner's visible active matches.

Dating interactions and matches have no effect on follows, social connections or messaging permissions. API responses contain dating record identifiers and action status only. They do not expose contact data, profile drafts, eligibility details, block direction or internal scores.

## Concurrency and data integrity

Dating mutations and social blocking take the same two account row locks in ascending ID order in one transaction. Eligibility and block state are checked under those locks for actions that require pair access. A generated nullable slot and unique key allow only one active directed interaction while retaining ended rows. The match unique key covers the ordered account pair. Database checks validate direction, type, lifecycle timestamps and reasons. Match termination updates both directions and emits a domain event after commit. New like and match events also dispatch after commit and contain internal identifiers only. Reliable notification delivery would need a separately approved outbox or equivalent.

## API and flags

All routes require Sanctum and independently verified adult eligibility. `DATING_MATCHING_ENABLED=false` is the default. It gates all six routes independently of `DATING_DISCOVERY_ENABLED`. List and mutation routes share limits of 20 requests per minute per account and 60 per IP.

| Route under `/api/v1` | Contract |
| --- | --- |
| `POST /dating/interactions/like` | Accepts `candidate_id`, the dating profile ID. Returns `data.status` equal to `liked` or `matched`, and `data.match_id` or null. |
| `POST /dating/interactions/pass` | Accepts `candidate_id`. Returns `204`. |
| `DELETE /dating/interactions/{candidate}` | Withdraws the caller's unmatched outgoing like. Returns `204`. |
| `GET /me/dating/likes` | Returns owner-only `data.items` with `candidate_id` and `data.next_cursor`. |
| `GET /me/dating/matches` | Returns owner-only `data.items` with match `id` and `candidate_id`, plus `data.next_cursor`. |
| `DELETE /me/dating/matches/{match}` | Ends the caller's match under the rules above. Returns `204`. |

Lists accept `per_page` of 1–30, default 15, and an opaque cursor bound to the account and list. Disabled and unavailable targets return generic `404` responses. Actors without access receive `403`, invalid input receives `422`, and pass or withdraw against an active match receives `409 dating_match_active`.

## Retention and launch decisions

Ended interaction and match rows are retained. There is no timer-based purge. Existing foreign-key account deletion cascades apply. Before enabling these routes, approve pass duration, reconnection policy, whether opt-out should retire outstanding consent instead of hiding it, deletion and backup retention, age assurance, and safeguards around any future notifications.
