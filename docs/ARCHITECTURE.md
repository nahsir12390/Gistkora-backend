# GistKora architecture

GistKora uses a modular Laravel monolith with a MySQL datastore and a versioned REST API for Flutter. Phase 1 uses Laravel's existing application structure. As features are introduced, group domain actions and policies by module while using Laravel's routing, validation, Eloquent and authorization conventions. Keep transport handling at the HTTP boundary and enforce business invariants in the module that owns them.

| Intended module | Responsibility and dependencies |
| --- | --- |
| Identity and Profiles | Google-first identity, account eligibility and progressive profiling. Supplies user identity to other modules. |
| People and Relationships | Friendship discovery, one-way follows and mutually accepted connections. Supplies the connection decision to Messaging. |
| Dating | Romantic discovery, voluntary participation and dedicated profile privacy. Uses account eligibility and consults Safety for access decisions. |
| Social Feed | Public and community posts and their interactions. Consults Communities for access to community posts. |
| Communities | Creation requests, initial administrator approval, membership and live discussions. Persistent community posts remain in Social Feed. |
| Messaging | Private conversations and free voice notes. Consults Relationships and Safety before allowing private messaging. |
| Safety and Moderation | Blocks, reports and moderation actions. Discovery and interaction modules consult the relevant safety policies. |

The Identity module validates Flutter Google ID tokens with Google's public signing keys and registers accounts transactionally. The account lookup uses the provider and Google subject. A general profile is created separately from the account and identity. API controllers return explicit self-account fields and Sanctum issues revocable bearer tokens. Future integrations include Reverb for real-time messaging, Firebase Cloud Messaging for push notifications and Filament for administration. Cloudinary remains a media provider candidate.

Protected account reads require both `auth:sanctum` and `can:use-account`. Future adult-only endpoints must require `auth:sanctum` and `can:access-adult-features`. The adult gate checks the current account state and verified eligibility server-side. Pending users can authenticate for onboarding and check their status.

Phase 3 extends the ordinary one-to-one profile. The Profiles module handles owner-scoped edits, the interest catalog, assignments and normalized photo storage. Exact-username lookup and photo retrieval require an eligible viewer and an eligible, active owner with a complete, public profile. Responses expose an explicit public field list. The Identity module records declaration-driven eligibility transitions in the same transaction as the account state update.

Phase 4 adds the Social Graph module. It manages directional follows and blocks and one connection per unordered account pair. It acquires both account row locks in ascending ID order before any pair mutation. Profile and photo lookups consult the shared symmetric block check. Future messaging must require a currently accepted connection and check account state and blocks at use time. Future Dating may consult these relationships as inputs while still enforcing dedicated consent, opt-in and visibility.

## Dating boundary

The Dating module owns the one-to-one dating profile, one-to-one preference set and reusable intention catalog. Owner-only APIs manage drafts, participation, pause and visibility. Ordinary profile responses never query dating data. The internal pair policy requires active, verified accounts, explicit opt-in, a complete dating profile and discoverable dating visibility for both participants, and checks blocks in either direction. Discovery remains unavailable by API.

Social permissions live on the ordinary profile. Visibility governs profile reads. Separate settings record general discoverability and allow incoming follows or connection requests. Private profile connection requests use explicit recipient acceptance and leave profile visibility intact. Future messaging will apply its own access policy using an accepted connection, account and block checks.

Local development uses the existing XAMPP database server at `127.0.0.1:3306`. Authentication and profile tests run in the separate `gistkora_test` schema with its own account. Authentication tests mock Google's key service. Foundation HTTP tests run without a database.

Phase 5B centralizes age and feature decisions in Identity's eligibility policy. Authentication, active account checks, declaration, and independent verification are distinct. Age-restricted accounts retain a limited safety surface. The Safety module writes categorized reports with an internal moderation state. The verification adapter is disabled and the approved adult-feature policy remains a launch dependency.

Phase 6A adds a Dating discovery query over both accounts' live readiness and consent, with bidirectional block exclusions, mutual intention filtering and deterministic ranking. List and direct lookup share the query and remain behind an off-by-default flag. Existing owner-only settings remain available.

Phase 6B adds dating interactions and matches. Matching and social blocking share ordered account locks. Dating events dispatch after commit. Dating edges grant no social connection or messaging permissions. See [Dating matching design](DATING_MATCHING_DESIGN.md).

Phase 7 adds a personal Feed module with centralized post and comment visibility, cursor reads, author-scoped mutations, private file delivery and confidential content reports. It reuses Identity, Social Graph and Safety rules. Shared JPEG normalization serves profile photos and feed media. See [Social feed design](SOCIAL_FEED_DESIGN.md).

Phase 8A adds a Communities module for operator-approved communities, memberships, roles and moderation. Persistent community content reuses feed storage and media utilities under a required community scope. Community and personal timelines remain separate. See [Communities design](COMMUNITIES_DESIGN.md).

Phase 8B adds persistent room messages and private Reverb invalidation hints. Room responses use current REST authorization, including membership and per-viewer blocks. Queued hints carry no message content and are dispatched after commit. See [Community rooms design](COMMUNITY_ROOMS_DESIGN.md).

Phase 9A adds one-to-one Messaging with a live accepted-connection gate, per-participant receipts and owner-scoped inbox state. Reverb uses empty account-scoped hints. Room and messaging auth share the signer and use separate channel policies and queues. [Private messaging design](PRIVATE_MESSAGING_DESIGN.md)

See [Product rules](PRODUCT_RULES.md), [Database plan](DATABASE_PLAN.md), [API conventions](API_CONVENTIONS.md), [Age assurance and safety review](AGE_ASSURANCE_AND_SAFETY_REVIEW.md), and [Dating discovery design](DATING_DISCOVERY_DESIGN.md).


## Phase 9B

Phase 9B adds private audio validation and storage under Messaging and a Notifications module for live-authorized inbox, preferences, Sanctum-bound device registration and queued FCM HTTP v1 delivery. Messaging, social graph, dating, feed and communities record supported notifications in their existing write transactions. See [voice notes](VOICE_NOTES_DESIGN.md) and [notifications](NOTIFICATIONS_DESIGN.md).


## Phase 10A

Phase 10A adds a Filament web panel at `/admin` with a dedicated administrator identity and guard, explicit permissions, and audited platform-management services. The mobile API continues to use Sanctum independently. See [Admin Dashboard](ADMIN_DASHBOARD_DESIGN.md).


## Phase 10B

The Safety module now owns case orchestration, evidence authorization, timed restrictions, appeals and essential account notices. Cases reference existing reports. The scheduler imports cases and ends eligible suspensions.
