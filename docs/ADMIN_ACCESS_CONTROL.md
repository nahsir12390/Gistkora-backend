# Administrator access control

Administrators use the dedicated `administrators` identity table and Laravel `admin` session guard. The Filament login applies its built-in five-attempt limiter, password checking and session rotation. There is no public registration, reset route, remember-me control, impersonation or mobile administrator token endpoint. Protected page and Livewire requests check the current administrator and session fingerprint. Changing a role, account status, or password invalidates prior sessions. Filament handles CSRF and logout. Production requires authenticator-app MFA for every administrator, with encrypted enrollment secrets.

| Role | Permissions |
| --- | --- |
| Super Administrator | Statistics, limited users, communities and review, interest management, eligibility aggregates, report aggregates, operations, audit logs, administrator role and status changes |
| Platform Administrator | Statistics, limited users, communities and review, interest management, operations |
| Safety Moderator | Statistics, eligibility aggregates, report aggregates |
| Support Officer | Statistics and limited users |
| Read-only Analyst | Statistics |

`AdminRole` defines the permission grants, and pages, read queries and write services use explicit permissions. An administrator cannot modify their own role or status. Changes serialize on the singleton administrator lock and preserve an active Super Administrator. Browser provisioning is unavailable.

## Provisioning

With explicit operator authorization, run `php artisan admin:provision` in an interactive terminal. Supply the name, email, explicit role and a confirmed password using the hidden prompts. The first administrator must be a Super Administrator. Passwords require at least 16 characters with mixed case, a number and a symbol, and accept up to 72 bytes. A trusted shell operator can provision further accounts. The audit record links the newly created identity and identifies the source as console provisioning with a null actor ID. Use controlled OS or bastion access to attribute the human operator. There are no seeded accounts.

Before production, configure HTTPS and secure, HTTP-only cookies, turn off application debug output, use a shared rate-limit/session store across instances, and test the MFA enrollment and challenge flow. Approve a recovery and emergency-access procedure before onboarding operators. Lock down access to the provisioning shell. Audit records are append-only through application workflows. Database operators can still change or remove records. Approve audit retention, external protected export and database privilege separation before launch.


## Phase 10B

Phase 10B adds granular case, assignment, evidence, action and appeals grants. Only Super Administrators initially receive the separate private message and voice evidence permissions. Assignment and a documented access purpose still apply.


## Phase 10C

Phase 10C renders role grants from the actual policy, filters chart series by privilege and authorizes moderation detail pages on the server. Evidence still uses the existing assigned-case authorization and audited access flow.
