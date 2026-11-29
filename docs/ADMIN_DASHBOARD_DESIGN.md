# Admin dashboard

The dedicated Filament 5 panel is at `/admin` and uses the GistKora text name, neutral Slate colors, responsive cards and tables, and Filament light and dark modes. Final brand assets remain pending. Navigation and direct routes use the administrator’s permission grants.

## Local setup

Filament 5.12.0 runs on the existing Laravel 12 and PHP 8.2. Enable the bundled PHP `intl` extension for Composer and the web PHP runtime. Enable `gd` for the full tests. Run `composer install`, `php artisan filament:assets`, and the additive migration on the verified database target. After an authorized operator provisions an administrator, use `php artisan serve --host=127.0.0.1` and visit `http://127.0.0.1:8000/admin`. See [Administrator access control](ADMIN_ACCESS_CONTROL.md) for provisioning and production requirements. [Filament installation](https://filamentphp.com/docs/5.x/introduction/installation)

## Platform management

- The dashboard uses database totals and 7-, 30-, 90-day or all-time registration counts, cached by role and period for 30 seconds. Active account status describes account standing. The application has no DAU or MAU tracking.
- Users are paginated and searchable by numeric ID or username prefix. Operators can filter by status, eligibility state and registration period. The list only loads approved identifiers and display fields. Authorized eligibility history summaries contain counts and create an audit entry.
- Communities are paginated, filterable by status and searchable by name prefix. The page displays membership totals and details. A confirmed approval or rejection invokes the existing community review service. Rejection requires a reason, and the named administrator audit commits with the domain change.
- Interests can be added, renamed, activated or deactivated. Deactivation hides the interest from the mobile catalog and prevents new selections in profiles and dating preferences, while existing selections remain until the user removes them. Usage counts show both types of selection. There is no permanent deletion action.

## Safety and operations

Eligibility summaries distinguish self-declaration, review, verified status, restriction and undeclared accounts. Reports show up to 100 recent aggregate date, reason and status groups per queue over the selected window. The panel does not include report investigations or eligibility decisions.

Feature flags display configured and effective values. Voice notes require private messaging, and push delivery requires in-app notifications. Keep restricted flags off until explicitly approved. Activate them through controlled configuration, after verifying dependent services and reviewing the feature’s safety gates.

System health checks the database and local voice storage directory, shows database job counts, and distinguishes configuration from verified availability. Reverb, Firebase, Google and audio-binary entries make no external service calls and do not expose configuration values. A configured FFprobe path does not establish that Windows permits it to run. Queue retry and service restart remain operator actions.

The audit log shows attributed actions, targets, outcomes, reasons, timestamps and request correlation IDs. Avoid putting private user content or credentials in review reasons. Detailed moderation, appeals, retention and independent eligibility processes are reserved for policy approval and Phase 10B.


## Phase 10B

Safety pages include the moderation dashboard, queue, assigned and escalated cases, restrictions, eligibility reviews and appeals. Case timelines show audited history and assigned reviewers can record encrypted notes.


## Phase 10C

Phase 10C groups dashboard statistics and adds database-backed Filament charts. The panel has collapsible navigation, a mobile drawer, local operator initials, shared tables and a read-only operations workspace. See [Admin UI design system](ADMIN_UI_DESIGN_SYSTEM.md).
