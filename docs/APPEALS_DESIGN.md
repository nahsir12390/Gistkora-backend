# Appeals and mobile safety contract

An affected user can file one appeal per appealable decision, within 30 days, with a maximum of three submissions during any 24 hours. These are configurable product defaults for review. An independent reviewer must start review before accepting, rejecting or closing an appeal. The original decision-maker may escalate, but cannot decide the appeal. Acceptance records the outcome and notifies the user. A separate authorized reinstatement or correction is required for any access change.

The `/api/v1/me/safety` routes use Sanctum and return `{"data": ...}`. A managed suspended account signs in through Google and receives `scope: "safety-only"`. Store the scoped bearer token and use it for these routes or logout. After reinstatement, sign in again for ordinary access. Existing unsuspended Google sign-in responses retain their original shape.

| Method and subpath | Contract |
| --- | --- |
| `GET /status` | `account_status`, `adult_eligibility_status`, and nullable `restriction` with `decision_id`, `reason`, `created_at`, `expires_at` |
| `GET /notices` | Paginated records with `id`, `type`, nullable `decision_id`, and `created_at` |
| `GET /decisions` | Paginated available decisions with `id`, `action`, `reason`, and `created_at` |
| `GET /appeals` | Paginated appeals with `id`, `decision_id`, `explanation`, `status`, nullable `outcome_reason`, `created_at`, and `updated_at` |
| `POST /appeals` | Positive integer `decision_id`, explanation of 10–2,000 characters. Returns 201 with `id` and `status: submitted` |
| `GET /appeals/{appeal}` | Owner-scoped appeal record, with the same fields as the listing |

Lists accept `per_page` from 1 to 50 and a server-issued `cursor`. They return `items` and nullable `next_cursor`. Authentication errors use `401 unauthenticated`. A scope violation returns `403 forbidden`. Missing or foreign resources use `404 not_found`. Duplicate or closed submission windows yield `409 conflict`, validation errors use `422 validation_failed`, and limits use `429 too_many_requests`. Appeal states are `submitted`, `under_review`, `escalated`, `accepted`, `rejected`, and `closed`. No confidential reporter identities, operator notes, or evidence are returned.

IDs are JSON integers, status and reason fields are strings, and database timestamps use `YYYY-MM-DD HH:mm:ss` in the application time zone (UTC). A notice type is the decision action code, `suspension_expired`, `appeal_received`, `appeal_accepted`, `appeal_rejected`, or `appeal_closed`. An expired suspension notice has a null `decision_id`. Format user-facing text locally using the type and reason codes.
