# Communities foundation

## Lifecycle and discovery

An active independently verified adult can submit a named community with a unique case-insensitive slug, optional description, interest and cover. Communities default private with approval required. Creation is pending. The author can manage their submission and inspect its status. An operator with trusted Artisan access can approve, reject, suspend or restore using `php artisan communities:review <id> <decision> --reason="<reason>"`. Platform review actions record a null application actor for the console origin. Deployment operators need separate shell access logging before rollout. Owners and moderators have no platform review permission. Pending, rejected and suspended communities are excluded from ordinary discovery and cannot publish. There is no owner transfer or closure workflow yet.

Public discovery supports literal name-prefix search, an optional primary `interest_id` from the existing catalog, and descending-ID cursor pagination. Public details, posts, comments and cover images are readable by verified adults, subject to blocks, account status and removal. Private communities allow those reads only for active members. An eligible user with a known ID can request access without obtaining details or membership information. Membership lists are available to active members. The requester can inspect their own membership state. A block between viewer and owner hides the community. A block between other members hides affected authors and roster entries in both directions. Responses do not identify a block or its direction.

## Membership and roles

Public communities may use open membership or approval. Private communities always use approval. Join is idempotent. A single row represents each account's membership and its pending, active, rejected or removed status. Leaving removes active or pending membership, except owners receive `409`. Rejected requests stay rejected and removed members cannot rejoin or read, including in public communities. Restoration and reapplication need a product decision.

| Role | Permissions |
| --- | --- |
| Owner | Change settings and cover. Promote or demote moderators. Review requests, remove members or moderators, and moderate scoped content. |
| Moderator | Review requests, remove ordinary members, and remove ordinary member content. Cannot alter settings, assign roles, act against the owner or other moderators, or moderate other communities. |
| Member | View permitted content and the roster. Create, edit and delete own posts and comments, like or unlike, and leave. |

Community mutations lock the community before participant or author records. This serializes membership, role and content changes within a community. Database uniqueness prevents two memberships for the same account. Moderation stores actor, target, reason, time, and relevant content IDs. Content moderation soft-deletes rows and leaves evidence available for separately authorized review. No staff moderation dashboard or audit read API is included.

## Posts, media and reports

Persistent community posts share the Phase 7 post, image, like and comment storage. Every route binds the exact community context. Personal feed, owner timeline, profile timeline and personal direct URLs select only rows with no community ID. Community visibility and membership control community rows regardless of the stored personal visibility field. Mutating posts, likes and comments requires active membership. Reads and confidential reports follow the community's content visibility policy. Covers and post images use the existing private disk and normalized JPEG delivery with authorization at read time. Removed members lose read and write access on the next request.

Reports reuse Safety reasons and the shared report rate limit. Community reports and the shared post/comment reports deduplicate by reporter, target and category. Reports start open and trigger no automatic suspension. There is no report listing or review endpoint in this phase. Role changes and publication share the feed write limit. Stable list cursors are bound to the viewer and list, and discovery scopes also include the search and interest filters.

## API

All paths use `/api/v1` and verified adult bearer authentication.

| Endpoint | Contract |
| --- | --- |
| `GET /communities`, `POST /communities` | Browse public communities or create a pending submission. Creation accepts `name`, `slug`, optional `description`, `interest_id`, `visibility`, and `membership_policy`. |
| `GET /communities/{community}`, `PATCH /communities/{community}` | Read permitted details or edit owner settings. |
| `GET/POST/DELETE /communities/{community}/cover` | Stream the permitted JPEG, upload multipart `image` as owner, or remove the cover. |
| `POST /communities/{community}/join`, `POST /communities/{community}/leave`, `GET /communities/{community}/membership` | Join/request, leave/cancel, and own membership status. |
| `GET /communities/{community}/members`, `GET /communities/{community}/membership-requests` | Cursor roster and moderator request queue. |
| `POST /communities/{community}/membership-requests/{membership}/{approve\|reject}` | Review a pending request. Requires `reason`. |
| `POST /communities/{community}/members/{member}/{promote\|demote\|remove}` | Change a scoped member's role or access. Requires `reason`. |
| `/communities/{community}/posts` and `/communities/{community}/comments` | Reuse Phase 7 CRUD, list, like, comment, media and reporting contracts under the prefix. Post creation and edits omit personal `visibility`. |
| `POST /communities/{community}/posts/{post}/moderate`, `POST /communities/{community}/posts/{post}/comments/{comment}/moderate` | Scoped moderation soft-deletion. Requires `reason`. |
| `POST /communities/{community}/report` | Confidential category report with `202`. |

## Before rollout

Validate index usage and latency with representative membership and posting load. Decide ownership transfer, closure and account deletion, restriction appeals or restoration, invitation handling for private IDs, report-review access, and retention for content, reports, audit rows and media objects. Posts referencing a community restrict physical community deletion to prevent an accidental purge. Phase 8B rooms use separate message storage and routes. See [Community rooms design](COMMUNITY_ROOMS_DESIGN.md).


## Phase 10A

Administrators with `community.review` can approve or reject pending submissions in Filament. Rejection requires a reason. The workflow reuses the CLI's existing review service and commits the administrator-attributed audit alongside the domain change.
