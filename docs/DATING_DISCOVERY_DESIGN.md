# Dating discovery backend foundation

## Access and privacy

The HTTP feature defaults off through `DATING_DISCOVERY_ENABLED=false`. This phase leaves it off outside tests. After authentication, disabled routes return `404`. When enabled in an isolated environment, the requester must have an active account, an independently verified adult decision, and an active, discoverable dating profile with a nonblank biography and intention. A self-declared adult in review remains ineligible. The same requirements apply to candidates. The query excludes the requester and any pair with a block in either direction. The detail endpoint uses the same filters and returns a generic `404` for unavailable candidates.

Current consent is read on every request. Pause, opt-out, hiding, loss of eligibility and blocking remove a pair from subsequent reads without a cache refresh. Pause and opt-out retain existing draft data. Ordinary profile visibility and relationship edges grant no dating access. The response allows only a dating profile ID and intention slug and name. It omits biography and other free text because those fields may contain contact or location details. It also omits account IDs, ordinary profile fields, preference values, verification metadata and scores.

## Compatibility and ranking

Each side's optional preferred intention must match the other side's published dating intention. A missing intention preference means no filter on that side. Shared interest counts use only explicit dating preference selections. Ordinary profile interests, follows and connections are excluded. Age ranges and broad location preferences are retained for the owner. They are deferred here because candidates lack a trusted age attribute and approved matching location data. Gender and sexuality are neither collected nor inferred for ranking.

The internal score is `same intention × weight + shared selected interests × weight`. The development defaults are 10 for an identical intention and 2 per shared interest. Configure them through `DATING_WEIGHT_SAME_INTENTION` and `DATING_WEIGHT_SHARED_INTEREST`. Ordering uses descending score followed by ascending dating profile ID. Scores and weights are absent from the API payload.

## API and pagination

| Endpoint | Contract |
| --- | --- |
| `GET /api/v1/dating/discover` | `data.items` contains `id` and `intention` objects with `slug` and `name`. `data.next_cursor` is opaque or null. Set `per_page` from 1–30, default 15. |
| `GET /api/v1/dating/discover/{candidate}` | Returns the same item shape. The ID is from the list. |
| `GET /api/v1/me/dating/discovery-settings` | Owner status, visibility, completion, missing fields, eligibility for future discovery and whether discovery is currently available. Update consent and preferences through the existing participation, pause, profile and preference routes. |

The shared list/detail rate limit is 30 requests per minute per account and 90 per IP, inside the existing account limit. Responses use the established JSON envelope and `Cache-Control: no-store` for successful reads. Invalid or cross-account cursors return `422`. Cursors are encrypted and authenticated, bound to the requester and ranking configuration. They advance by score and ID. Ordering is stable for unchanged data. Live preference or profile edits can move an entry between pages, so pagination is not a snapshot.

## Database and remaining approval

MariaDB filters and ranks the result set. PHP reads at most one page plus a lookahead row. The query reuses the dating state index, unique profile and preference owner keys, the composite preference-interest primary key and existing block indexes. No migration is required. Score is computed from current preferences, so database sort cost depends on the eligible cohort. Confirm representative query plans, concurrency, and latency before rollout.

Approve the age-assurance policy, launch and safety controls, candidate presentation fields, anti-enumeration thresholds and ranking defaults before enabling discovery. Add location or age compatibility only after approval of suitable data and consent. Dating remains a core MVP pillar.

Phase 6B adds indexed exclusions for outgoing likes, unexpired passes and any retained match for the pair. Both list and detail use those exclusions. Incoming likes do not change discovery visibility. See [Dating matching design](DATING_MATCHING_DESIGN.md).
