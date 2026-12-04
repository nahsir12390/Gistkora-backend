# Development roadmap

| Stage | Proposed scope |
| --- | --- |
| Phase 1 | Framework and MySQL inspection, versioned API routing, Sanctum foundation, health, JSON conventions, CORS, automated tests and design documentation. |
| Phase 1.5 | Verified the XAMPP database connection and applied the foundation migrations. |
| Phase 2 | Google ID token verification, identity and profile storage, account and eligibility states, Sanctum issuance and revocation, and isolated authentication tests. Live Flutter and Google verification requires approved client IDs. |
| Phase 3 | Progressive ordinary profiles, profile photos and privacy, normalized interests, and audited self-declaration states. Defines the dating privacy boundary and proposes the 18+ review policy. |
| Phase 4 | One-way follows, explicit connection consent, blocking, and backend profile visibility enforcement. Provides the relationship foundation for future discovery and messaging. |
| Phase 4 hardening | Independent social permissions, private-profile connection requests, cooldowns, relationship audit events and owner block management. |
| Phase 5A | Owner-only dating profiles and preferences, consent, pause and readiness checks. Dating remains a core MVP pillar. |
| Phase 5B | Versioned self-declaration, feature capabilities, locked underage decisions, confidential reports and a disabled verification provider contract. |
| Phase 6A | Discovery eligibility, mutual intention filtering, deterministic ranking, private cursor pagination and feature-flagged API routes. Live discovery remains off. |
| Phase 6B | Likes, passes, withdrawals, mutual matching, unmatch, post-commit domain events and discovery exclusions. Discovery and matching remain off. |
| Phase 7 | Personal posts, chronological feed, private file delivery, incremental likes and comments, and confidential content reporting. |
| Phase 8A | Approved communities, public discovery, membership and roles, separate persistent posts and audited moderation. Live discussions remain a later phase. |
| Phase 8B | Gated General text rooms, persistent history, reconnect, confidential reporting and private Reverb hints. |
| Phase 9A | Gated one-to-one text messaging, receipts, inbox preferences, revocation and confidential reporting. |
| Phase 9B | Gated private voice notes, notification inbox, preferences, device registration and queued FCM HTTP v1. |
| Next proposed phase | Approve feature-level age assurance, report triage, appeals and data retention. Validate Flutter onboarding with live Google sign-in and design any approved independent verification integration before adult discovery. |
| Subsequent MVP slices | Validate Flutter integration and moderation workflows ahead of staged feature rollout. |
| Future integrations | Evaluate Filament for moderation and Cloudinary before choosing cloud media infrastructure. |

Any further implementation requires approval. The order of the later MVP slices is a proposal. Dating remains in MVP scope.


## Phase 9B

Before rollout, approve limits and retention, validate mobile recordings and Firebase delivery on real devices, and complete eligibility assurance and moderation policy review.


## Phase 10A

Phase 10A delivers the Filament administration foundation, read-only safety overviews, interest management, and audited community approvals. Phase 10B can add approved report triage and account or eligibility decision workflows, including evidence and appeals rules.


## Phase 10B

Phase 10B added the case queue, confidential evidence, eligibility review, restrictions, appeals and essential notices. Phase 10C can improve the admin UI after operational policy review.


## Phase 10C

Phase 10C refines Filament navigation, responsive layouts, reporting charts, tables and the moderation workspace. The next step is an operational staging review before Flutter integration and public rollout.

## Phase 11E interactive chat

The Phase 11E.4–11E.7 implementation adds curated topics, authorized shared gist cards, conversation collections, and consent-based games. See [Interactive chat expansion](INTERACTIVE_CHAT.md) for the versioned contract, relationship semantics, migrations and two-device checklist. Phase 11F remains behind review.

Phase 11E.8 prepares the [staging deployment and device acceptance](PHASE_11E8_ACCEPTANCE.md).
