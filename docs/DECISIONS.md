# Decisions

## Phase 1

- Use one Laravel application and MySQL with modules introduced as their features are built.
- Reserve `/api/v1` for product routes. Use a public liveness endpoint and check database connectivity separately.
- Configure native-client bearer tokens through Sanctum. Disable Sanctum's cookie endpoint and session guard fallback for this API.
- Allow browser callers through an environment-configured exact-origin list. Default to an empty list.
- Run Phase 1 HTTP tests without database access.

## Phase 2

- Use the verified Google subject as the stable sign-in key. Require Google's verified email claim for registration and reject collisions with other accounts. Treat the email as account metadata and keep the scaffold's local email-verification timestamp unset.
- Issue hashed, revocable Sanctum bearer tokens with a 30-day lifetime. Logout revokes only the current token. Suspension blocks new tokens and protected reads. Unexpired tokens can be used again if an account is later reactivated unless they were explicitly revoked.
- Use an explicit server-controlled eligibility state. All new users are pending and the adult gate stays closed until a trusted process marks the account verified.
- Run authentication persistence tests on `gistkora_test` with database-scoped credentials, transactional isolation and mocked Google public keys.

## Phase 3

- Complete profile onboarding with a username and display name. Default ordinary profiles to private and make interest sharing separately opt-in.
- Use the existing MariaDB server for a small, bounded, re-encoded profile photo and its metadata. Serve it through the profile access rules.
- Record self-declarations in a transaction with the status change. A declaration can request review or indicate ineligibility. Phase 3 exposes no reviewer or administrative approval route.

## Phase 4

- Gate graph creation and reads to eligible adults. Require a complete public target profile for new follows and requests. Permit active-account cleanup and safety actions across eligibility states.
- Handle crossed requests with an explicit conflict. A separate recipient action is required for consent. Reject, cancel and remove delete the live row and allow a later new request under the same access rules.
- Delete both directions of follow and the pending or accepted connection when either account blocks. Suppress blocked pair relationship and profile data in both directions. Keep each direction of block independent.

## Phase 4 hardening and Phase 5A

- Incoming connection requests use an independent owner preference, enabled by default for accounts with a profile. Ordinary discoverability defaults off. New follows require a public profile and the independent follow permission. Existing follow edges stay in place when visibility changes and confer no extra access.
- Development cooldowns are 24 hours after a recipient rejects a request and 15 minutes after a requester cancels. Configure them with `CONNECTION_REJECTION_COOLDOWN_SECONDS` and `CONNECTION_CANCELLATION_COOLDOWN_SECONDS`. Both apply to another request in the original direction. The longer applicable window wins. Audit events support cooldown enforcement and have no public API.
- The starter dating intentions are serious relationship, casual dating, friendship leading to a relationship, and exploring connections. They are editable future catalog policy.
- Dating visibility defaults hidden. Verified users must explicitly opt in and independently choose visibility. Pause preserves drafts and visibility preferences. Opt-out withdraws readiness and hides the profile immediately. The owner delete action clears dating data. Future account deletion must preserve the same cascade and define handling of caches, exports and backups.

## Phase 5B

- The MVP preference is free self-declaration. It records the applicable prompt version and provides no independent verification. A repeat adult claim cannot reverse an underage restriction.
- Keep adult discovery, matching and chat closed. Preserve existing verified-only participation and social gates. Maintain a restricted report and block path for active underage accounts.
- Keep categorized reports private with an internal status and duplicate suppression. Approval is required for staff roles, review transitions, appeals, lawful basis and retention.
- Keep independent verification disabled. The [age assurance review](AGE_ASSURANCE_AND_SAFETY_REVIEW.md) records Nigerian compliance questions and the future provider security requirements.

## Phase 6A

- Leave discovery disabled. Preserve the independently verified adult gate and explicit dating consent on both sides.
- Filter by mutual preferred intention and rank by identical intentions and shared dating preference interests. Omit criteria that lack trustworthy candidate data. Return minimal candidate fields and keep scores private.
- Use existing schema indexes. Validate performance with a representative cohort and confirm launch settings and candidate display fields before rollout.

## Phase 6B

- A mutual match requires two directed likes, independent of the social graph. Both dating feature flags remain off.
- Passes have a configurable seven-day development default. Unmatched and blocked former matches stay suppressed. Pausing and opting out hide existing consent records, pending approval of the final withdrawal policy.
- Retain ended rows while retention policy is pending. Approve reconnection, launch limits and notification safeguards before enabling the feature.

## Phase 7

- Feed interactions and viewership use the existing verified adult gate. Private is the default post visibility. Explicit public posting can coexist with a private ordinary profile.
- Personal posts use chronological pagination. One normalized JPEG variant is stored on a dedicated private disk. Follow filters and dating matches do not broaden visibility.
- Approve report triage, reviewer access, content and report retention, orphan file reconciliation and backup deletion before rollout. Confirm limits and query latency with a representative cohort.

## Phase 8A

- Require initial trusted operator approval. Use private and approval-required defaults. Public readable content is separate from the permission to publish, which requires active membership.
- Enforce removed-member exclusion and keep rejected requests closed pending a restoration and appeal policy. Limit moderator authority to ordinary members and content within the assigned community.
- Reuse shared content storage with a required community scope. Before rollout, approve ownership transfer, closure, audit retention, report staffing, shell access tracing and deletion behavior.

## Phase 8B

- Share empty private Reverb hints and deliver messages only through REST with current membership and block checks. An open stale socket can still observe activity timing. Review channel rotation or per-recipient signaling before rollout if that residual metadata is unacceptable.
- Preserve deleted messages for scoped moderation. Approve retention, operational staffing, deletion synchronization, and production queue and WebSocket limits before enabling rooms.

## Phase 9A

- Derive chat access from a live accepted social connection and pair eligibility. Retain hidden history after revocation and restore access if a new connection is accepted. History restoration after a newly accepted connection was approved on December 1, 2026. Retention remains a separate rollout decision.
- Send content-free account hints and fetch authorized messages through REST. Defer typing until ephemeral per-pair authorization can be enforced. Approve TLS and queue operations, local cache behavior and restricted report review before enabling messaging.

## Proposed independent age-verification policy for approval

- **Eligibility.** Verify only that the claimant is at least 18 and that the result belongs to their account. Prefer an approved age-only attestation from a trusted issuer. Review a redacted proof-of-age document only if a fallback method has been explicitly approved. Google sign-in and self-declaration are onboarding signals.
- **Evidence handling.** Prefer keeping only an over-18 result, verification method and decision reference. If temporary evidence is approved, use encrypted dedicated private storage, access limited to assigned reviewers, logged access, and no public links, general application logs, or profile storage. Set deletion expectations for backups before collecting evidence.
- **Proposed retention.** Delete raw evidence within 7 days after a final decision and after 30 days for abandoned submissions. Retain the minimal decision and access audit for 12 months after the decision or last appeal resolution, subject to approved deletion and legal-hold rules. These periods require review before rollout.
- **Review.** An authorized reviewer assigned to the case evaluates evidence under a versioned policy. Block self-review and record the reviewer, decision, reason code, method, policy version and timestamp in an append-only audit trail. Send conflicting or inconclusive cases to a separate reviewer. Support a documented appeal with an independent reviewer. A reviewer needs an evidence-backed decision to set `verified`.
- **Limitations.** Self-declaration can be false and review may exclude users without acceptable evidence. Attestations and redacted evidence still require account binding and fraud handling. Evidence collection, access controls, retention enforcement and reviewer tools require approval and implementation. Phase 3 cannot verify age.

## Pending approval

- Supply approved Google client IDs and validate sign-in using an actual Flutter Google flow.
- Approve the proposed evidence, processing basis, reviewer permissions, retention, deletion and appeal rules before real collection or reviewer decisions. Confirm notice and data rights handling with the appropriate compliance reviewer.
- Decide account recovery and explicit identity linking, plus session management and rotation beyond current-session logout.
- Approve final cooldowns, relationship audit retention and restricted staff access. Pruning must preserve active cooldown windows or move enforcement to a separate expiry record.
- Approve private follow requests separately. The proposed design uses a separate pending request with explicit owner approval before creating a follow, plus reject/cancel and block cleanup. The existing directed follow stays the approved edge.
- Review whether private-profile requests should require a shared contact token or invitation, rather than just a known user ID. Review dating starter intentions, regional preference options, retention and consent history before launch.
- Confirm dating visibility and discovery rules, moderation workflows and the retention of sensitive data before designing the affected tables and policies.
- Provide trusted Flutter Web origins if a browser build is planned. Decide the media provider when voice-note storage is designed.


## Phase 9B

Phase 9B defaults voice notes to AAC-LC M4A, 120 seconds and 5,120 KiB, subject to review. All Phase 9B flags default off. Local private audio and the database queue support the initial deployment. Push requires explicit account consent. Retention, legal holds, essential security notices, launch gating and Firebase rollout require approval.


## Phase 10A

Use a dedicated admin identity with five roles, production authenticator MFA, and an application append-only audit log. Approve final branding, operator recovery, audit retention and Phase 10B safety workflows before rollout.


## Phase 10B

Review the proposed severity rules, retention periods, appeal window, specialist escalation and age-assurance launch criteria. The seven restricted feature flags stay off. There is no automated evidence purge.


## Phase 10C

Use Filament’s bundled controls, charts and fonts. The provisional name and accent are configurable presentation choices. Formal accessibility review and official branding remain pending. Phase 10C changes no schema or restricted runtime flags.

## MVP age gate update

A recorded 18+ self-declaration under the current policy can satisfy the server age gate. It preserves the original declaration and independent verification state. Underage, rejected, suspended, undeclared and stale-policy accounts remain restricted, subject to existing independently verified accounts. Feature switches, dating consent, privacy and accepted connection rules continue to apply. The external verification provider remains disabled.

- Approved on 2 December 2026. Authorized chat participants can see the other participant's ordinary display name in chat. Keep the independent profile visibility rules.

## R1A Dating Mode identity and consent design

The product direction is one main account and profile, with optional Dating Mode and independently authorized dating fields. The proposed source, revision, withdrawal, and legacy account rules are recorded in [Dating Mode identity and consent](DATING_MODE_IDENTITY_AND_CONSENT.md). R1B has begun with display-name consent and discovery-first navigation. Revision-bound optional source consent and withdrawal are implemented locally. Staging and physical acceptance remain open.
