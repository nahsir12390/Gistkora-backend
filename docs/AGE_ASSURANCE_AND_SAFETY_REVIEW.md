# Age assurance and safety review

## Implemented policy

The preferred MVP onboarding prompt is “Are you 18 years or older?” The answer and server-validated policy version record what the account declared and when. They cannot establish the person's actual age, control of the account or authenticity of supporting evidence. Google sign-in verifies identity with Google and supplies no age proof. A minor can misstate age or sign up under another identity. Potential harms include grooming, harassment, exploitation and exposure to adult content.

| Account state | Current access |
| --- | --- |
| Active with no declaration or an adult self-declaration | Basic onboarding and private dating drafts. Adult-gated functions stay closed. Adult self-declaration enters `review_required`. |
| Active with an existing independent verification decision | Existing verified-only social and dating participation controls remain available. Discovery, matching and private chat stay closed. |
| Active and age-restricted | Own eligibility and account status, reporting, block management and logout. Profile, dating and social interaction routes are denied. A new adult claim requires independent review. |
| Suspended | No new sign-in or protected feature access. An existing token can log out. |

Phase 5B does not enable adult dating discovery using self-declaration. The team has no confirmed basis to conclude that self-declaration alone is sufficient for this product. Before launch, approve a feature-by-feature access policy with Nigerian counsel and the safety lead. Record findings, mitigations and criteria for revisiting the policy.

## Nigerian privacy and child protection

- Section 31 of the Nigeria Data Protection Act addresses reliance on consent for children's data and appropriate mechanisms to verify age and consent. The Act identifies government-approved identification as an appropriate mechanism. Counsel should assess the applicable lawful basis, whether the proposed mechanism is appropriate for adult dating, how to handle detected minors' data, and how notice, rectification and deletion requests should work. A policy acknowledgment in onboarding does not determine the lawful basis. [Nigeria Data Protection Act 2023](https://ndpc.gov.ng/wp-content/uploads/2024/03/Nigeria_Data_Protection_Act_2023.pdf)
- Section 277 of the federal Child's Rights Act defines a child as someone under 18. Confirm applicable state child-protection laws, escalation and reporting obligations, and reviewer procedures for suspected harm before launch. [Child's Rights Act 2003](https://edojudiciary.gov.ng/wp-content/uploads/2022/03/Childs-Right-Act-2003.pdf)
- Assess the need for a data privacy impact assessment under section 28 and NDPC implementation guidance. Include profiling risks, safeguards for minors, vendor access, cross-border transfers, notices, and security controls. [NDPC General Application and Implementation Directive](https://ndpc.gov.ng/wp-content/uploads/2025/03/NDP-ACT-GAID-2025-MARCH-20TH.pdf)

## Safety and retention proposals for review

Keep suspected-underage reports confidential and prioritize them for trained reviewers. Treat a report as a signal that needs triage. Approve a process for temporary restrictions, trusted review, corrections and appeals, and escalation of suspected harm. Do not give moderators access to reports or age history before role-based authorization, audited access and staff procedures are in place.

Store only the answer, timestamp, policy version, account decision, minimal audit and report categories. This phase collects no date of birth, NIN, BVN, identity documents or biometrics. Propose reviewing active declaration records at account closure and keeping restricted reports and audit records only as long as an approved safety, dispute or legal-hold purpose requires. Exact expiry periods, deletion and backup schedules, lawful bases and exceptions need approval. Existing foreign keys cascade these records when an account is deleted. Approve any limited evidence-preservation exception before enabling automated account deletion.

## Future provider path

The provider contract creates an expiring session and retrieves a minimal age-threshold result over an authenticated server channel. The default adapter returns unavailable for both operations. There are no provider routes or external API calls.

For an approved integration, persist a unique provider/session reference bound to the account, policy and expiry. Verify webhook signatures against raw bytes with configured keys and a bounded timestamp window. Verify the result and session binding through the provider's authenticated channel. Persist a unique provider/event ID, lock the session and account, and atomically record the decision, audit and processed event. Ignore exact replays, reject expired or mismatched events, and send conflicting terminal results to review. Authenticate key rotation and avoid trusting client-submitted statuses. Store the threshold result and minimal decision metadata; keep raw documents and biometric images out of GistKora.


## Phase 10B

Administrators can open an eligibility case tied to a declaration event, request further review, or reject eligibility. Independent verification remains available only through a future approved process under the existing provider contract. No government ID, biometric evidence, or identity images are collected.
