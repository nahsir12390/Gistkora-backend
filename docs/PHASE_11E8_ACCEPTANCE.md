# Phase 11E.8 staging acceptance

## Proposed deployment

After approval, push the reviewed backend and mobile commits to `fix/dating-demographics` and `fix/phase-11c1-session-privacy`. Verify the backend commit in Render's deployment history. Use the existing staging database and keep the current media configuration.

Confirm staging has a current recovery point. Verify the Render startup command runs the normal forward Laravel migrations. The pending migrations add optional message metadata, the shared collection, game records and the connection reference. Inspect the startup log for all three migrations and check the health endpoint. Preserve staging data by using the forward migrations and carrying out validation with disposable accounts. If startup fails, inspect the failed migration and prepare a forward fix. An application rollback requires a release compatible with the additive schema.

After the approved backend deployment is healthy, build an Android staging APK against the verified Render HTTPS and Reverb endpoints. Install it on both Android devices. Run the [interactive chat acceptance checklist](INTERACTIVE_CHAT.md), record each result by device and account, and capture screenshots from both roles with synthetic content. Test notifications in the foreground, minimized, and with the screen locked.

## Acceptance boundaries

Firebase sends a generic alert and the notification record ID. The foreground Open action and Android system taps, including cold starts, use the current authenticated session to mark that notice read and resolve its destination. Laravel checks notice ownership and current conversation access. A pending game invitation can open that game through the conversation. A cancelled or expired invitation falls back to the conversation. If permissions change, the app displays an unavailable state. Live delivery and taps still require the device run.

An accepted social connection is required by the interactive endpoints. A dating match alone grants no access. Unmatching can preserve the connection. A block or disconnect removes access to the collection and ends access to games from that connection. A newly accepted connection restores access to the independent shared collection under current gist visibility, while the previous game stays unavailable. Deleting a participant's chat history preserves the separate shared collection.

Phase closure requires a verified staging deployment and the two-phone run, including Android push navigation.

## Assertion count

The 346-assertion change between the two 174-test reports came from moving two repeated database-identity assertions into an exception-based precondition in 173 test and fixture setups. The guard still checks the database and account, and it now additionally requires loopback. The test count and behavioral assertions were preserved.
