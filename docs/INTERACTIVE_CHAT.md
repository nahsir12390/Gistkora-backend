# Interactive chat expansion

## Implementation

11E.4 adds seven curated topic categories. Flutter cycles through a category before repeating. The server resolves the topic ID and sends the question as a normal replyable message with an activity label.

11E.5 adds references to personal and community gists. The composer can choose from personal feed or mutually accessible communities. A gist can also be shared from its feed card using the accepted-connection picker. The backend independently checks the sender's and recipient's access on share. Preview and original media access use current authorization, and unavailable sources reveal no preview, image path or source identifier. The optional note belongs to the private message.

11E.6 adds a conversation collection. Either participant may save or remove an item. A unique conversation and post constraint prevents duplicates and preserves the original saver. Blocking or disconnecting hides the collection and denies changes. A newly accepted connection restores the collection subject to current post visibility. Delete chat for me hides timeline history and keeps the separate, explicitly saved collection. Messages hidden by that deletion cannot newly be saved through the old message ID. Deleted or restricted gists render as unavailable and can still be removed by a participant.

11E.7 adds consent-based Truth or Dare and Guess My Answer. The inviter cannot accept their own invitation. Truth or Dare alternates across three rounds and permits skipping or ending. An optional typed answer goes into the reportable conversation timeline. Guess My Answer receives both choices privately and releases the two submissions in one server transition. Scores count correct guesses over three rounds. A new invitation is needed for a replay. Games attach to the accepted connection ID, so deleting that edge prevents the old game from resuming after reconnection. Game invitation and answer messages reuse chat notifications and reporting. In-game activity signals carry no private answers.

The existing ordered account pair lock serializes invitations, commands, shares, collection updates and relationship mutations. Stable message IDs and per-user request UUIDs make retries safe. A command records its fingerprint and rejects a changed replay. Revision guards protect turn changes from stale actions. Participants may submit guesses for the same round from the same revision, because each has an independent, immutable submission slot. Reverb sends existing account-scoped refresh hints. Flutter refetches authorized data, polls active games while foregrounded, and refreshes on resume.

## Versioned API

All paths below are under `/api/v1` and reuse Sanctum, adult capability, messaging feature and access rules. Writes share the existing messaging rate limit.

| Method and path | Purpose |
| --- | --- |
| `GET /conversations/{id}/topics` | Curated categories with topic IDs and questions |
| `POST /conversations/{id}/topics` | Share `topic_id` with a `client_message_id` |
| `GET /me/chat-share-targets` | Accepted connections with optional `search` and `cursor` |
| `GET /conversations/{id}/share-communities` | Mutually accessible communities with cursor pagination |
| `POST /conversations/{id}/shared-gists` | Share `post_id`, optional `body`, and `client_message_id` |
| `GET /conversations/{id}/saved-gists` | Authorized collection with optional `before_id` |
| `PUT /conversations/{id}/saved-gists/messages/{message}` | Save an accessible shared message's gist |
| `DELETE /conversations/{id}/saved-gists/{item}` | Remove a collection item |
| `GET /conversations/{id}/games` | Latest game for the current accepted connection |
| `POST /conversations/{id}/games` | Invite with `kind` and `request_id` |
| `POST /conversations/{id}/games/{game}/actions` | Command with `action`, `request_id`, `revision`, `round`, and action-specific input |

Existing history and send responses use additive `activity` and `gist` properties. `gist` is present for live gist messages and is null when access is unavailable. The app retrieves originals through the ordinary authorized personal or community post endpoints.

## Storage and device acceptance

- The gist migration adds optional message references and a shared collection table. Game migrations add a persistent game row, a request ledger, and a nullable foreign key to the accepted connection. All three top-level changes are additive.
- For a local USB run, start Laravel on `127.0.0.1:8000` with messaging enabled only in that process, and use the existing Flutter local defines for the API URL and approved Google server client ID. Run `adb -s <serial> reverse tcp:8000 tcp:8000` separately for each device. This setup allows REST checks without exposing the server to the public internet. Use an approved controlled endpoint with Reverb and FCM configured for WebSocket and background push acceptance.
- Use two dedicated synthetic accounts with a fresh accepted connection. Keep a third synthetic account for unauthorized access. Use separate real Android handsets to test foreground, reconnect and background notifications.
- From A, rotate through a topic category and share. Reply from B. Verify the message appears once if the sender retries after a delayed response.
- Share a text gist, a photo gist, and a private-community gist when both have access. Try again with B outside the private community. Change source visibility, remove membership, then reopen the preview and original from B. Verify unavailable states and media denial.
- Save the same gist from both phones. Verify one entry and correct attribution. Remove it, check peer synchronization, then save again. Delete A's chat history and verify the previously saved collection remains separate. Disconnect the pair and verify collection and game access are revoked.
- Play Truth or Dare from an invitation, decline and cancel one invitation, then accept a fresh one. Verify alternating turns, answer as a chat message, skip, and end. Play through three Guess My Answer rounds, confirm the first submission is hidden, check scores after simultaneous reveal, and replay. Submit from both devices at nearly the same time.
- Background one phone during an invitation, reconnect it, and verify current authorized state. Check account switching, block revocation, keyboard layout, large text, TalkBack, and reduced motion.

The MariaDB and isolated PostgreSQL 16.4 checks include two worker processes contending for the same game round under the existing pair lock. Live Reverb, Firebase delivery, broader stress runs and the two-device checklist require separate acceptance.
