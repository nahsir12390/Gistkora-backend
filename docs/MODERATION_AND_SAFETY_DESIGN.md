# Moderation and safety design

The moderation queue references unresolved account, personal and community feed, room, community, and private message reports. A private voice report retains its original message reference. The importer processes up to 250 new cases per source per run and deduplicates each source and report ID. Cases opened from age declarations reference the existing declaration event. Reporters are never included in user notices, appeals, or queue evidence responses.

## Triage and permissions

Cases progress from open to assigned, then to under review, awaiting information, escalated, resolved or dismissed. Actions enforce valid transitions, an assigned reviewer, and an explicit permission. Assignment and decisions lock the case row. Account decisions additionally lock the affected account row. A declared conflict escalates and releases an assigned case. An administrator whose email matches the reporter or affected user is denied case actions. Operators must declare other relationships that the platform cannot infer.

| Existing role | Phase 10B grants |
| --- | --- |
| Super Administrator | Queue, assignment or reassignment, review, escalation, case evidence, private text and voice evidence, content actions, suspension and reinstatement, community restrictions, eligibility, independent appeals, moderation audit |
| Safety Moderator | Queue, claim, review, escalation, ordinary case evidence, independent appeals |
| Platform Administrator, Support Officer, Read-only Analyst | Existing Phase 10A grants |

Routine case evidence requires an assigned operator and a structured access reason. Evidence links are short-lived, operator-bound, audited and reauthorized on every request. Private text and voice each require their own grant. The response contains only the reported record. Reported post images are individually opened from the private disk. Local audio supports authenticated Range requests and private no-store headers. Specialist-classified child safety and non-consensual intimate content cases deny ordinary evidence access, including to Super Administrators. There is no general private-content search or evidence export.

Evidence reflects current retained records. Historical submissions did not capture reliable media or body snapshots. Removal preserves the row and existing media references and uses the ordinary deletion and visibility gates. Content restriction uses the same tombstone or hidden-content behavior as removal. A community activity restriction keeps authorized reads and safety actions available while stopping new posts, comments, likes, room messages and memberships. Suspension and soft closure have separate audit actions and use the same inaccessible state, preserving membership and ownership. Restoration requires a separate audited action.

Suspensions revoke Sanctum tokens. Suspension expiry and authorized reinstatement leave age state, blocks, relationships, matches and content unchanged. Managed suspended accounts can exchange verified Google identity for a safety-only token. Essential account notices use a separate persistent inbox and work with all optional notification flags off. Production age assurance remains unresolved. Eligibility reviews can request review or reject eligibility. There is no admin verification action or collection of identity documents, images, or biometrics. The existing disabled age-assurance provider contract remains the future integration point.


## Phase 10C

The moderation case workspace separates case metadata, timeline, internal notes, decisions, appeals and evidence controls. Confidential evidence is requested through the existing reason, assignment and audit workflow.
