# Private voice notes

Voice notes are free and one-to-one. They require the private messaging and voice flags, active adult-eligible participants, an accepted social connection and no block in either direction. Authorization runs before processing, under the shared account-pair lock at finalization and on every playback request.

The `PRIVATE_VOICE_NOTES_ENABLED` flag defaults to false and requires `PRIVATE_MESSAGING_ENABLED=true`.

## Audio and retries

The provisional limits are 5,120 KiB and 120 seconds. Flutter should record AAC-LC in an M4A container. The server inspects the actual container and one AAC-LC stream, checks measured duration, decodes with strict error handling and re-encodes mono AAC-LC at 24 kHz and 48 kbps with metadata stripped. A separate probe checks the generated file. Missing binaries or processing timeouts return 503. Unsupported, corrupt or excessive audio returns a validation error when processing is available. Install maintained FFmpeg and FFprobe binaries authorized to run for the API account and set `FFMPEG_BINARY` and `FFPROBE_BINARY` via PATH or absolute paths. Configure the web server and PHP upload limits for multipart overhead and cap concurrent PHP/audio processing in deployment. The Windows workstation blocked the portable FFprobe executable through Application Control, so validate the full process on an approved host before rollout. [FFmpeg downloads](https://ffmpeg.org/download.html)

Send multipart `client_message_id` (UUID) and `audio` to `POST /api/v1/conversations/{conversation}/messages/voice`. Keep the same UUID and original bytes for a retry. An identical retry returns 200 with the existing message. Creation returns 201. Reuse with changed bytes, a text message or a deleted message returns 409. The response contains the conversation ID, message ID, sender ID, timestamp, type, audio metadata and authenticated playback path. Conversation-level read and delivery watermarks are returned as `receipts`. The client can refresh those watermarks via conversation detail and use the existing receipt endpoints.

Flutter should support recording cancellation, upload progress, pausing and resuming playback and playback progress. Keep a pending recording in app-private temporary storage and reuse the original bytes for reconnect retries. Remove temporary copies after cancellation, acknowledgement or logout. A 403/404 requires refreshing authorization before further attempts. For offline playback, avoid persistent shared caches and refresh authorization before downloading again.

## Storage and delivery

The `voice_notes` disk is local private storage by default. Audio gets a randomized object key and the database stores metadata. To introduce object storage, update the disk configuration and keep it private. Local delivery supports authorized Range requests, with 206 for a valid range. Other adapters currently stream the full authorized response. Responses carry private, no-store cache policy. Never publish or proxy-cache this path. Already-downloaded audio cannot be remotely erased from another device. This system does not provide end-to-end encryption.

Audio is staged before message and metadata creation. A failed write or losing retry cleans up its staged object. Run `php artisan voice-notes:orphans` to count possible unreferenced objects older than 24 hours. Reconcile the count against a same-environment database and storage snapshot before taking any action. Soft-deleted audio remains referenced for potential moderation. Approve retention and legal-hold handling before enabling purge. Back up private storage and the database together with restore tests. Budget storage growth, backup copies, transfer bandwidth, encode CPU and worker memory based on measured usage.
