# Social feed backend

## Access and lifecycle

All feed routes require Sanctum and the existing independently verified adult gate. Posts are owned by their author and default to `private`. Public posts are visible to eligible authenticated viewers. The `connections` option requires a currently accepted social connection. `private` means owner only. Both directions of blocking hide posts, comments and media. A follow or dating match grants no additional access. The author must also be active and eligible to appear in feeds. Comment authors are checked separately for eligibility and blocks.

An explicit public post is independent of ordinary profile visibility. Post and comment responses expose the author ID with the content. Ordinary profile fields are omitted. Username-based post lists use the published-profile rules before selecting visible posts. The owner can use `/me/posts` without publishing a profile. Soft-deleting a post removes its details, media and comments from application reads. Deleting a comment removes it from the list and visible count. Reports and deleted content rows are retained while policy is pending.

## Images

The API validates detected JPEG, PNG or WebP content, file size and dimensions, then decodes and re-encodes it with PHP GD. It stores one JPEG display variant per image, at most 1600 pixels on its long side and 1 MiB, without preserving source metadata. Source images up to 2048 pixels per side are accepted. The dedicated `feed_media` disk is private, with no public symlink or serving route. A future private cloud adapter can replace that disk configuration.

Media metadata is stored in MariaDB. The API returns relative authenticated media paths, dimensions, MIME type and size. Delivery checks post visibility and media ownership of the parent before streaming. Responses use `Cache-Control: no-store` and `X-Content-Type-Options: nosniff`. Upload failure removes staged objects where possible. Image replacement commits new metadata before old files are removed. A process crash or cleanup failure can leave an unreferenced object. Reconciliation, backup deletion and final media retention need rollout policy.

Defaults are 2,000 characters per post, 1,000 per comment, four images per post and 2 MiB per uploaded image. The corresponding `FEED_*` environment settings appear in `.env.example`. PHP and web-server request size limits also apply.

## Feed and mutations

The default feed is newest-first by post ID, backed by a single visibility-filtered query. It includes recent public posts, permitted posts by accepted connections and the viewer's own posts. `scope=following` narrows to followed authors and still applies visibility. Encrypted cursors are bound to the account and list scope. Default page size is 20 and maximum 40. Edits do not reorder results. Changes to visibility, blocks and deletions can remove a record between pages. Newer posts appear when refreshing page one. Pagination does not freeze a snapshot.

MariaDB uses chronological and visibility indexes and a unique composite like key. Feed reads batch image metadata for one page and use indexed counts rather than per-entry PHP queries. Like totals count stored likes without exposing likers. Comment counts are viewer-specific and exclude ineligible or blocked commenters. Create and edit return the changed post. Like and unlike return the updated state and count. Comment writes return the changed comment or null, post ID and visible count, so Flutter can update a single item. Comments are flat.

Account locks serialize writes with changes by the author and the existing block workflow. Surface query plans and latency on a representative workload before rollout. Larger workloads may justify separate read models or counter materialization after measuring MariaDB query costs.

## Reporting and limits

Reports reuse the Safety categories, confidential status convention and shared per-account report limit. Only currently visible posts and comments can be reported through the feed. The database suppresses duplicate reports per reporter, target and category and enforces the comment-to-post reference. Reports begin open and trigger no automatic suspension. There is no public report listing or staff moderation route. Review access, triage, evidence retention, and deletion remain pending.

Content writes share 30 requests per minute per account, report submission shares the 10-per-minute account report budget, and all routes share the existing account limit. [API routes](API_CONVENTIONS.md#phase-7-personal-feed)
