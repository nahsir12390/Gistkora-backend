# Moderation operations

Run Laravel's scheduler to import cases and expire temporary suspensions. Both operations are bounded and repeatable. Run `php artisan moderation:sync` or `php artisan moderation:expire` locally to verify the workflow. A temporary suspension remains in effect until expiry processing succeeds. Monitor job execution and queue lag.

## Proposed triage

Default priority is normal. Suspected underage participation, threats, and non-consensual intimate content start at high priority. Child safety reports start critical. Assigned moderators may raise or lower routine priorities. Escalate urgent credible threats and suspected exploitation to the designated safety lead. For suspected child sexual abuse material, use the specialist classification and avoid opening, copying, downloading, or forwarding it through ordinary tools. Preserve the minimum reference and obtain qualified guidance on the correct recipient, reporting duty, timeline and scope. The proposed priority rules and specialist runbook need approval. Report volume alone creates no enforcement decision.

## Evidence and retention

Disable request-body and response-body recording for moderation and appeals in proxies, tracing tools and application monitoring. Audits carry event type, actor, target, reason code and outcome, never evidence contents. Appeal explanations and internal notes are encrypted with the Laravel application key. Back up the key and use controlled rotation. Grant operators independent accounts and require production MFA. Restrict database access and arrange protected audit exports before launch.

As a working proposal, review continued retention of reports, cases, restriction history and appeals 12 months after closure, retained evidence and removed objects 90 days after closure, and audit logs after 24 months. Approve actual periods, deletion controls, authorized legal holds and backup handling before activating cleanup. Legal preservation overrides ordinary disposal. No automated purge or legal-hold workflow is active.

Seek qualified Nigerian legal review on lawful basis, minimization, sensitive or child data, subject rights, preservation and disclosure, breach duties, and applicable online safety reporting rules. [Nigeria Data Protection Act](https://ndpc.gov.ng/wp-content/uploads/2024/03/Nigeria_Data_Protection_Act_2023.pdf) · [NDPC implementation directive](https://ndpc.gov.ng/wp-content/uploads/2025/03/NDP-ACT-GAID-2025-MARCH-20TH.pdf)

An established Reverb connection may continue receiving payload-free change hints until it disconnects. REST rejects subsequent unauthorized requests and new channel authorizations. Flutter should close subscriptions, clear cached gated content, and refresh auth scope when an endpoint returns 401 or 403. Prior downloads cannot be erased remotely. Production testing of service enforcement and operator escalation remains required.
