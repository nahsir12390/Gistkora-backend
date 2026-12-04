# Phase 11E.8 staging acceptance

## Proposed deployment

After approval, push the reviewed backend and mobile commits to `fix/dating-demographics` and `fix/phase-11c1-session-privacy`. Verify the backend commit in Render's deployment history. Use the existing staging database and keep the current media configuration.

Confirm staging has a current recovery point. Verify the Render startup command runs the normal forward Laravel migrations. The pending migrations add optional message metadata, the shared collection, game records and the connection reference. Inspect the startup log for all three migrations and check the health endpoint. Preserve staging data by using the forward migrations and carrying out validation with disposable accounts. If startup fails, inspect the failed migration and prepare a forward fix. An application rollback requires a release compatible with the additive schema.

After the approved backend deployment is healthy, build an Android staging APK against the verified Render HTTPS and Reverb endpoints. Install it on both Android devices. Run the [interactive chat acceptance checklist](INTERACTIVE_CHAT.md), record each result by device and account, and capture screenshots from both roles with synthetic content. Test notifications in the foreground, minimized, and with the screen locked.

## Acceptance boundaries

The in-app notification inbox resolves destinations through authorized REST. The Android system push uses a generic refresh payload and currently does not route a tap directly to a conversation. Track direct routing separately from alert delivery.

An accepted social connection is required by the interactive endpoints. A dating match alone grants no access. Unmatching can preserve the connection. A block or disconnect removes access to the collection and ends access to games from that connection. A newly accepted connection restores access to the independent shared collection under current gist visibility, while the previous game stays unavailable. Deleting a participant's chat history preserves the separate shared collection.

Phase closure requires a verified staging deployment, the two-phone run, and a decision about direct Android push navigation.
