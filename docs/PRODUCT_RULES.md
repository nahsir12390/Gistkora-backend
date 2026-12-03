# Approved product rules

**Connect Before You Match** guides dating, friendship, the social feed and communities. The platform serves eligible adults across Nigeria, particularly students.

- Registration is Google-first with progressive profiling. Accounts require verified adult eligibility before adult-only discovery or dating access. Google sign-in starts a pending account onboarding flow.
- A follow is one-way. A connection requires mutual acceptance.
- Private messaging requires an accepted connection. Free voice notes are available in private chats.
- Dating is a core MVP feature. Participation is voluntary, users can opt in or out of dating discovery, and dating profiles have dedicated privacy controls.
- Users can request community creation. Administrators approve those requests initially.
- The platform supports public posts and community posts. Live community discussions are separate from persistent posts.
- Blocking, reporting and moderation are essential.
- Voice calls, video calls and payments are outside launch scope.

Open choices are recorded in [Decisions](DECISIONS.md).

## Account states

- Account status is `active` or `suspended`. Suspended accounts are denied sign-in and protected account reads. An existing session can still log out.
- Profile onboarding starts at `pending` and completes with a username and display name. Biography, photo, and interests are optional. Profile completion and adult verification are independent.
- Ordinary profiles and interest sharing default to private. Cross-account profile and photo reads require active, verified adult accounts and an explicitly public, complete profile.
- Adult eligibility requires age 18 or older. `pending` means no declaration has been recorded. `review_required` means an adult claim is awaiting trusted verification. `rejected` means an underage declaration in Phase 3. `verified` requires an approved verification process and remains separate from the temporary MVP adult gate. Active accounts with an adult declaration under the current policy may use adult-gated features when their respective feature switches are enabled. Legacy `ineligible` is reported as `rejected`.
- A declared-underage or previously rejected account needs independent review before its decision can change. It retains eligibility status, report and block management access. Google sign-in and self-declaration establish no proof of age.

## Relationship states

- A follow is a single directed edge. It grants no new profile or content access.
- An absent connection can become pending by request. Only the recipient can accept it. A crossed request stays pending until the recipient explicitly accepts. Only the recipient can reject, and only the sender can cancel. Either participant can remove an accepted connection.
- A block takes precedence in both directions for interactions and profile reads. Blocking removes both follows, any pending request and any accepted connection. Unblocking removes only the caller's block and restores no relationship.
- Adult eligibility and active account status are required to create or accept social edges. Active accounts can remove their own edges and use blocking even with pending eligibility. Public profile privacy continues to apply independently of relationship state.

Private profiles can receive connection requests when their incoming setting permits it. The recipient must explicitly accept. Follow permission applies to public profiles only in this phase. An authorized chat participant can see the other participant's display name in the inbox and conversation header. Private profiles and their other fields remain subject to profile visibility rules. General discoverability and future messaging authorization are separate from incoming relationship settings.

**Gist first. Sparks follow.** Dating remains a core MVP pillar. Participants explicitly opt in, choose dating visibility independently, and may pause, opt out or delete their dating data. Active, unverified accounts can prepare owner-only drafts. A declaration of age grants neither dating participation nor discovery readiness.

The MVP preference is a free age self-declaration prompt and a future independent verification upgrade. Phase 5B keeps discovery, adult matching and private chat closed. The eligibility policy for launch requires separate legal and product approval.

Phase 6A prepares discovery for independently verified adults who explicitly opt in, complete their dating profile and enable dating visibility. Pausing, withdrawing consent or blocking takes effect on subsequent reads. Discovery remains disabled pending approval. Dating remains a core MVP pillar.

Phase 6B requires two active likes to create a dating match. Likes and matches remain independent of following, accepted connections and messaging. Either participant can end an eligible match, and blocking terminates dating edges in both directions. Matching remains disabled pending approval.

Personal posts default to private. Eligible adults can explicitly publish a public or connections-only post. A social connection must be accepted to grant connections-only access. Blocks override post, comment and media access, and deleted content is excluded from all feed reads.

Community creation retains initial operator approval. Public community content is readable by eligible adults unless access is removed or blocked. Private content and all publishing require active membership. Community privileges apply only within the relevant community. Persistent posts are separate from live discussions.

Community rooms require active membership and the existing verified adult gate. Blocks hide the affected authors' messages from REST reads. Rooms start with text-only General discussions and remain disabled pending operational and safety approval.

One-to-one text messaging requires two active, verified adults with an accepted social connection and no block. A removed connection or block hides retained content. Authorized recipients may still submit confidential reports through the restricted safety route. Messaging remains disabled pending rollout approval.


## Phase 9B

Voice notes are free for eligible adults in accepted one-to-one social connections. Blocking and connection removal revoke future authorized playback. Push is opt-in, uses generic text and honors conversation mute and category preferences. No promotional or routine community-room notifications are emitted. Essential notice policy remains for approval.


## Phase 10A

Administrator access is assigned explicitly and uses least privilege. Community approvals reuse their trusted review workflow. Eligibility and confidential reports are aggregate reads in this phase. Sensitive mobile content remains outside the admin panel.


## Phase 10B

Report counts do not determine guilt. Moderation requires named decisions and structured reasons. Appeal outcomes preserve the source decision, and an accepted appeal does not restore account access automatically.

A visible pending or accepted connection can open a private profile page showing only its private status. Private profile content and photos remain restricted. Blocked and ineligible accounts remain unavailable.
