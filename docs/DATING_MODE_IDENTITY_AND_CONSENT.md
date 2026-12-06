# R1A · One profile and Dating Mode consent

Status: R1A direction accepted to start R1B. The first R1B implementation covers display-name consent and discovery-first navigation. Photo, bio, and interest reuse is implemented locally. Physical and staging acceptance remain open.

## Product experience

A person owns one GistKora account and maintains one main profile. Dating Mode adds optional dating settings and a preview of what eligible people can see in Dating. The default identity on new dating cards is the main profile's display name. Keep the username, account identifier, email, raw birth date, verification data, and ordinary profile links out of dating cards. A match alone grants no private messaging access. Chat continues to require an accepted mutual social connection.

The activation preview shows the name, calculated age, permitted state, relationship intention, and each optional field the owner selected. New profiles begin with no optional social fields selected. Use separate controls for the photo, bio, and selected interests. The preview identifies whether each field comes from the main profile or a dating-specific customization. Explain that explicit consent can share a selected field in Dating even while the ordinary profile is private. Ordinary profile privacy and discoverability remain separate from Dating Mode.

Collect only missing data required by the existing age, demographic, and dating policies. Keep a photo, biography, and interests optional. Preferences are ordinary Dating Mode settings, with the existing defaults and validation. Any mandatory biography check must be reconciled across profile completion, discoverability, interactions, and Flutter routing before R1B enables the revised flow.

## Field and update rules

| Field | Source and opt-in | When the source changes | When the owner withdraws |
|---|---|---|---|
| Display name | Use the main display name for new activation; show it explicitly before activation. | Use the current main name after an accepted rename. The rename form should disclose that an active Dating Mode card uses this name. | The name is part of a visible dating identity. Pause or leave Dating Mode to hide the card. |
| Photo | Choose no photo, approve the currently previewed main photo, or upload a dedicated dating photo. | Replacing or deleting the approved main photo immediately hides it in Dating. A replacement requires a new preview and approval. A dedicated dating photo is independent. | Stop serving the approved source or override immediately. Deleting a dedicated photo must not reveal the main photo. |
| Biography | Choose no bio, approve the currently previewed main bio, or write a dating-only bio. | Editing or clearing the approved main bio hides it in Dating until the owner explicitly approves the changed version. A dating-only bio is independent. | Hide it immediately. Removing a dating-only bio must not fall back to main-profile text. |
| Interests | Approve a specific subset of main-profile interest IDs. Keep this selection separate from discovery preference interests. | Removed interests disappear immediately. Newly added or re-added interests require explicit selection. | Remove the selected IDs from Dating without changing the main profile or discovery preferences. |

Main profile visibility, ordinary Discover settings, and normal interest visibility do not opt a person into Dating or grant permission to share a Dating field. Dating consent can be revoked independently. Pausing hides the dating card and its photos while preserving the owner's selections. Resume rechecks eligibility and current source consent. Leaving disables access immediately and clears optional main-profile sharing permissions. Existing match, interaction, and owner-delete behavior must remain governed by their existing lifecycle rules. The main profile and accepted social connections remain available under their own rules.

## Backend contract for R1B

- Keep the source of truth for the main identity in UserProfile. Keep participation, dating visibility, intention, preference, demographic, and eligibility data in the existing backend structures. Preserve the existing dating profile ID and public candidate conventions. R1B may add source and consent metadata through additive migrations compatible with MariaDB and PostgreSQL.
- Save authorization per field and bind photo and bio consent to a verifiable source revision. Approve the revision shown in the preview and validate it inside the save transaction. If the source changes before save, return a conflict and require a fresh preview. Serialize share, edit, revoke, and source-removal operations so a stale request cannot restore consent. Keep only the minimal metadata needed to prove what was approved. Avoid duplicating or logging raw media, text, or eligibility records as part of consent bookkeeping.
- On every discovery, likes, matches, and media response, enforce the existing account, eligibility, participation, visibility, block, and context rules before resolving fields. Resolve approved source versions through the Dating module. Serve images only through authenticated dating photo endpoints with access checked on every request and private no-store caching. Previously issued dating photo URLs must stop serving revoked content. Recheck dating cards on app resume and after local edits, and invalidate protected image state using source revision or equivalent.
- Keep social profile access and dating access independent. Source authorization exposes only the explicitly shared field in the authorized dating response. It grants no access to the main profile, general photo route, relationship data, or private interests outside Dating. Existing likes and matches gain access only under the same context-specific permission checks.
- Prefer the existing protected photo stores, using a dating-authorized read for a consented main photo. Keep the existing dedicated photo store for overrides. A missing, revoked, or stale source should result in an absent field. Keep notification and real-time payloads free of profile data that would bypass request-time authorization.

## Existing accounts and rollout

Keep existing dating records, preferences, visibility, likes, matches, and dedicated media intact. Preserve existing dating names, biography consent, and dedicated photos as legacy settings until the owner is shown the unified preview. An existing match must not disappear solely because its owner has not seen the new setup screen. Do not copy social fields into existing dating profiles or opt anyone into reuse. In the preview, explain the switch to the main display name before applying it. Keep a legacy name until the owner accepts that switch. Existing dating-only photo and bio choices can remain as appearance customizations.

Before rollout, verify mixed legacy and new records on both database engines, and preserve existing protected media URLs and their access controls. Keep feature switches governed by environment. Deployment and live user migration remain separate approval checkpoints.

## R1B acceptance cases

| Area | Required evidence |
|---|---|
| Defaults and preview | New activation shows the existing main name, optional fields default to off, and preview matches authorized server responses. |
| Legacy data | Existing names, media, matches, and preferences survive upgrade. No field is shared simply because it exists on a main profile. |
| Edits and revocation | Replacement, deletion, stale preview submission, and concurrent writes do not expose unapproved content. Removing an override exposes no fallback. Re-added interests require new selection. |
| Protected access | Verify discovery, likes, matches, cached cards, and older photo URLs after withdrawal, pause, leave, suspension, eligibility loss, blocking, and context loss. Verify unrelated accounts cannot retrieve the material. |
| Boundaries | Main profile privacy remains independent. No dating data appears on social surfaces. No chat access comes from a match alone. |
| Device | Verify setup and preview on the Galaxy and verify discovery and revocation from a second dedicated account before acceptance. |

## Review decisions

The proposed privacy default is to require renewed approval for changed photos and biographies, rather than sharing future edits automatically. The proposed transition preserves an existing dating name until its owner accepts the main name. These rules apply to the remaining R1B implementation.

## R1B implementation checkpoint

The forward migration adds a default-false display-name consent column. GET /api/v1/me/dating/profile returns the main name and the current choice to the owner. PATCH on the same route accepts explicit main-name consent with the displayed name from the preview. A mismatch returns dating_preview_changed and rolls back. Activation opts in and saves required details in one transaction. Unified-mode profiles can omit biography. Legacy profiles keep their previous completion semantics and dating name. Discovery, likes, and matches resolve the current main name only for users who opted in to reuse it. Existing dating media stays independent.

Flutter opens discovery directly when active, ready, and enabled, and moves owner controls into Dating settings. Offline or unavailable discovery continues through the existing error state. The optional source controls and server-side revocation are described below. Staging and physical acceptance are open.

## Optional sources implementation

GET /api/v1/me/dating/profile returns owner-only source previews and revisions. PATCH accepts an optional main_sources object. An omitted key preserves that choice. A null photo_revision or bio_revision withdraws that source. An empty interest_ids array clears selected interests. The server checks the revision and ownership before granting access, and returns dating_source_changed for stale approvals. Source edits and approvals serialize on the existing owner lock. Removing a main interest also removes Dating consent for that ID, even if the interest is re-added later.

Discovery returns the permitted bio and selected interests. Discovery, likes, and matches issue an authenticated, grant-specific path for an eligible shared photo. Existing dating-only image paths continue to serve only dating-only photos. Uploading a dating-only photo withdraws main photo consent. To switch from a dedicated photo to the main photo, remove the dedicated photo before granting consent. Editing or deleting a main photo or bio invalidates the corresponding approval. Leaving Dating Mode clears reuse grants and selections. Pausing preserves preferences while existing Dating readiness checks hide the card and deny its photo.

A forward migration adds source revisions and grant fields. Existing profiles start with no main-photo, bio, or interest reuse. Media bytes remain in the existing protected stores. Keep the mobile and backend revisions paired in acceptance builds so the Flutter composer can submit the new contract.
