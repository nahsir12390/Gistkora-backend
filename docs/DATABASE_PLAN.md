# Database plan

The local application datastore is the MySQL-compatible server bundled with XAMPP. These relationships describe intended ownership and constraints for future migrations.

| Area | Planned relationships and invariants |
| --- | --- |
| Identity and profiles | An account owns its general profile and can be associated with an external Google identity. A provider identity should uniquely resolve to an account. Sanctum tokens belong to their token owner. |
| Dating | An account can have a dedicated dating profile. The dating module owns discoverability and dating privacy settings. |
| Following | A directed relationship links follower to followed account. Prevent duplicate edges and self-follows. |
| Connections | A request links the initiating and receiving accounts. Mutual acceptance produces the accepted relationship. Protect the account pair against concurrent duplicate connections. |
| Communities | A user submits a creation request, and an administrator records the decision. Users and communities relate through memberships. Live discussions belong to a community. |
| Social feed | Each post belongs to an author and can belong to a community. Interactions reference their actor and target. Apply visibility checks before reading or interacting with posts. |
| Private messaging | Conversations have participants who require an accepted connection for private messaging. Messages belong to a conversation and sender. Voice notes reference protected media. |
| Safety | Blocks link two accounts directionally. Reports reference a reporter and target. Moderation decisions reference their actor and target or report. |

Design foreign keys, uniqueness constraints, indexes and transactional state changes alongside the feature queries they serve. Define deletion, retention and access rules before adding migrations that store sensitive or moderated content. Phase 1 adds Sanctum's token migration to the existing Laravel scaffold.

## Phase 2 account schema

| Migration | Change |
| --- | --- |
| `2026_11_23_180000_add_account_states_to_users_table` | Makes the scaffold password nullable for Google accounts and adds account, onboarding and adult eligibility states. Existing rows default to active accounts with pending onboarding and eligibility. Rolling back the states preserves password nullability so existing Google accounts remain valid rows. |
| `2026_11_23_180001_create_authentication_identities_table` | Links identities to users. Unique constraints cover provider and case-sensitive subject, and user and provider. |
| `2026_11_23_180002_create_user_profiles_table` | Adds a one-to-one ordinary profile with a nullable display name. |

Google registration creates the user, identity, profile and first token in one transaction. The existing unique email blocks conflicting registrations. The Sanctum token table stores hashed bearer tokens and expiration. This phase stores neither birth dates nor eligibility documents.

## Phase 3 profiles and eligibility

| Migration suffix | Change |
| --- | --- |
| `190000_extend_user_profiles` | Extends `user_profiles` with a nullable, case-insensitive unique username, biography, visibility and interest sharing. Existing profile relationships and display names are preserved. |
| `190001_create_profile_interests` | Creates the interest catalog and starter entries. The `profile_interest` pivot has a composite primary key, foreign keys, and a reverse lookup index. |
| `190002_create_profile_photos` | Adds one photo per profile. A bounded JPEG BLOB and its MIME type, dimensions, and size are updated together. Profile JSON queries select metadata only. |
| `190003_create_adult_eligibility_events` | Records the account, actor, prior and new states, reason and timestamp for declaration-driven transitions. Account deletion cascades to its subject events. The application appends events alongside the existing account state update. |

The username is nullable until chosen. A profile becomes complete once a username and display name exist. Replacement of an interest selection is serialized per account. The catalog starts with ten general interests and has no recommendation logic. The database stores neither birth dates nor verification evidence.

## Phase 4 social graph

| Migration suffix | Change |
| --- | --- |
| `200000_create_follows_table` | Directed follower-to-followed edge. Composite primary key prevents duplicates. Reverse index supports follower queries. A check constraint rejects self-edges. |
| `200001_create_connections_table` | One row per ordered lower/higher account pair. The requester belongs to the pair and status is `pending` or `accepted`. Both participant columns have status and cursor indexes. |
| `200002_create_user_blocks_table` | Directed blocker-to-blocked edge. Composite primary key, reverse index, and self-edge check. |

All account references are foreign keys with cascade deletion. Pair mutations acquire user locks in ascending ID order before reading or writing relationship state. A block and the removal of both directed follows and any connection occur in one transaction. Reject, cancel and remove delete the live connection row.

## Phase 4 hardening and Phase 5A

| Migration suffix | Change |
| --- | --- |
| `210000_add_relationship_settings` | Adds explicit discoverability and incoming follow and connection permissions to existing profiles. |
| `210001_create_relationship_events` | Stores actor, peer, action and time. The actor/peer/action/time index supports request cooldowns. Both user references cascade on account deletion. |
| `210002_create_dating_profiles` | Adds the initial intention catalog and one dating profile per account. A state constraint protects opt-out and visibility, and a participation/visibility/ID index supports future candidate reads. |
| `210003_create_dating_preferences` | Adds one preference set per dating profile and a composite-key interest pivot. Foreign keys prevent orphaned rows, and an age constraint enforces an optional paired adult range. |

Deleting a dating profile removes its preferences and preference assignments. Deleting the account also removes its dating profile and dependent rows. Intention references restrict catalog deletions while in use. Opt-out immediately resets visibility and retains the owner's draft. Media, identity evidence and dates of birth are outside this schema. Backup deletion windows and relationship audit retention remain policy decisions.

## Phase 5B age assurance and safety

- `220000_record_age_declarations` adds the last declaration, timestamp and accepted policy version to `users` and the policy version to eligibility events. The existing eligibility column remains the decision record. Historical declaration events are backfilled without inferring consent. Prior underage declarations take precedence over later self-declared adult claims and set the account decision to rejected. Rolling back the added columns does not reverse those restrictions.
- `220001_create_user_reports` adds a minimal category and internal moderation status, with reporter and target foreign keys, a uniqueness constraint per category and a queue index by status and time. Account deletion cascades to related reports. Retention and exceptions require policy approval.

## Local XAMPP database

GistKora uses the database server already running in XAMPP. The XAMPP Control Panel labels it **MySQL** and the server identifies itself as MariaDB 10.4.32. Laravel uses its built-in `mariadb` connection with PHP's `pdo_mysql` driver. Use the **MySQL** row in XAMPP Control Panel to start the existing instance when needed.

| Setting | Verified local value |
| --- | --- |
| Host and port | `127.0.0.1:3306` |
| Schema | `gistkora` |
| Character set and collation | `utf8mb4`, `utf8mb4_unicode_ci` |
| Application account | `gistkora_dev@127.0.0.1` |
| Database grants | `SELECT`, `INSERT`, `UPDATE`, `DELETE`, `CREATE`, `ALTER`, `INDEX`, `REFERENCES` on `gistkora.*` |

For a new workstation, create the schema and scoped account from a private local administrator session. Set the connection values and the account password in the ignored `.env`, then run `php artisan config:clear`. Use `php artisan db:show --database=mariadb` to confirm the server and schema before running `php artisan migrate --database=mariadb`. Use `php artisan migrate:status --database=mariadb` to check the recorded migrations.

Phase 1.5 verified the running server, selected schema and authenticated account through Laravel. All four forward migrations ran in batch 1 on the empty local schema. They created the Laravel scaffold tables for users, sessions, password resets, caching and queues, plus Sanctum tokens and the migration ledger.

Phase 2 applied the three account migrations in batch 2 after verifying the local schema and application account. The development user count was preserved.

Phase 3 applied the four profile and eligibility migrations in batch 3. The existing development user and profile counts were preserved, and the catalog contains ten starter interests.

Phase 4 applied the three social graph migrations in batch 4 on the confirmed development schema. Existing user and profile counts were preserved.

Phase 4 hardening and Phase 5A applied four additive migrations in development batch 5. Existing user, profile, follow, connection and block counts were preserved.

Phase 5B applied both migrations in development batch 6. Existing account, eligibility event, profile and graph row counts were preserved. The development database contained no historical declaration events to backfill.

Phase 6A reuses the dating participation and visibility index, unique profile and preference foreign keys, the composite preference-interest key and both-direction block indexes. The discovery query ranks by a computed score and uses ID as a stable tiebreaker. No migration or development data change is required. See [Dating discovery design](DATING_DISCOVERY_DESIGN.md).

Phase 6B adds `230000_create_dating_interactions` and `230001_create_dating_matches`. The tables use account foreign keys, state checks, an active direction unique key, and a canonical pair unique key. Owner indexes support cursor reads and closed edges preserve history. Account deletion cascades to both tables. No automated retention job is configured. See [Dating matching design](DATING_MATCHING_DESIGN.md).

Both Phase 6B migrations ran in development batch 7. Existing account, profile, preference, connection and block row counts were preserved.

Phase 7 adds `240000_create_personal_feed` and `240001_create_content_reports`. Posts and comments use soft deletion and indexed parent/author timeline access. Likes use a composite primary key. Media rows hold generated private object keys and metadata. Reports reference the post and, if present, a comment under that post. A generated target slot makes post-level and comment-level duplicate protection work with nullable comment IDs. The files themselves are stored outside MariaDB. See [Social feed design](SOCIAL_FEED_DESIGN.md).

Both Phase 7 migrations ran in development batch 8. Existing account, dating, relationship and user report row counts were preserved.

Phase 8A adds `000000_create_communities` under the November 24 migration prefix. It creates communities, memberships, moderation actions and community reports. Membership uniqueness covers the account and community, and status indexes support scoped reads. A nullable, indexed `posts.community_id` links persistent posts to communities and leaves existing personal rows personal. Likes, comments, media and content reports reuse their parent post relationship. Physical removal of a community with posts is restricted. See [Communities design](COMMUNITIES_DESIGN.md).

The Phase 8A migration ran in local development batch 9. Existing row counts were preserved, and existing posts retained a null community ID.

Phase 8B adds `2026_11_24_010000_create_community_rooms`. It adds rooms unique by community and slug, indexed room history, per-author retry uniqueness, confidential message reports, and a nullable room message reference on moderation actions. It creates General for existing active communities. Soft deletion preserves message evidence. See [Community rooms design](COMMUNITY_ROOMS_DESIGN.md).

The migration ran in local development batch 10. Existing row counts were preserved. The local schema had no active communities requiring a General room backfill.

Phase 9A adds `2026_11_24_020000_create_private_messaging`. Canonical pair uniqueness governs conversations. Participant rows hold receipt watermarks and preferences. A composite foreign key limits message authors to participants, and the sender/client UUID key suppresses retries. Reports use scoped message and reporter references with category uniqueness. Access status is derived from the live social connection and blocks. [Private messaging schema](PRIVATE_MESSAGING_DESIGN.md#storage-and-local-integration)

The migration ran in local development batch 11. Existing row counts were preserved.

### Test isolation

PHPUnit starts with the database connection forced to `none`, in-memory cache and sessions, and a synchronous queue. Authentication and profile tests explicitly select `auth_testing`, confirm the server-selected `gistkora_test` database and test account, and wrap each case in a rolled-back transaction.

Social graph feature tests use the same rollback setup. Concurrency tests verify the same schema and account in each worker, commit two isolated fixtures so independent database sessions can see them, and delete only those fixtures in cleanup.

On a new workstation, provision `gistkora_test` and `gistkora_test@127.0.0.1` on the local XAMPP server. Give the test user the grants listed for the development account, scoped only to `gistkora_test.*`. Set `AUTH_TEST_DB_PASSWORD` privately in the ignored `.env` or `.env.testing`. Run `php artisan config:clear`, `php artisan migrate --env=testing --database=auth_testing`, and `composer test`. PHP OpenSSL is used to generate the ephemeral signing key for the mocked Google verifier tests.

Profile photo uploads require PHP GD with JPEG support. On this XAMPP workstation, use `php -d extension=gd -S 127.0.0.1:8000 -t public` for local photo development and `php -d extension=gd vendor/bin/phpunit` to exercise the upload lifecycle. When GD is disabled, the suite exercises the upload-unavailable response.


## Phase 9B

Phase 9B adds one `private_message_audio` record per voice message, `push_devices` bound to Sanctum sessions, account `notification_preferences`, recipient-scoped `in_app_notifications`, and per-device `push_deliveries`. Unique constraints deduplicate inbox subjects and registrations. Audio bytes stay in private storage. Tests remain isolated in `gistkora_test`.

Migration `2026_11_24_030000_create_voice_and_notifications` ran as batch 12 on local XAMPP MariaDB 10.4.32 at `127.0.0.1:3306` against `gistkora`. The existing user, conversation, message, match, post, community and connection counts matched before and after the additive migration.


## Phase 10A

Phase 10A adds `administrators`, `administrator_access_lock`, and `administrator_audits`, plus an `active` flag on `interests`. The migration ran as batch 13 on local XAMPP MariaDB `gistkora` and on isolated `gistkora_test`. Sampled existing table counts matched across the development migration.


## Phase 10B

Phase 10B added seven case, conflict, decision, note, restriction, appeal and notice tables, a targeted audit index and the `communities.activity_restricted` flag. The additive migrations ran on local `gistkora` as batches 14 and 15 and on the isolated test database. Sampled preexisting counts and all administrator rows matched before and after.
