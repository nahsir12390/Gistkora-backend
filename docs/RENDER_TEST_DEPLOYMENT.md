# Render test deployment

Deploy the backend development branch as a Render Docker Web Service. Use an empty Neon PostgreSQL database for this test environment. Keep the existing XAMPP database and local .env for development. Create the Neon project as gistkora-staging with only PostgreSQL enabled. Choose the same region as Render where available. In Neon Connect, select your staging database and copy its direct connection URL with pooling turned off. Keep that URL in Render environment settings.

## Render settings

- Repository and branch are Gistkora-backend and fix/dating-demographics.
- Runtime is Docker, Dockerfile path is ./Dockerfile, and health check is /api/v1/health.
- Set APP_ENV=production, APP_DEBUG=false, APP_URL to the Render HTTPS origin, and SESSION_SECURE_COOKIE=true. Laravel uses the HTTPS scheme for generated admin asset and Livewire URLs when the production APP_URL is HTTPS.
- Generate a new APP_KEY privately and set it on Render. Keep it stable across deployments.
- Set DB_CONNECTION=pgsql and DB_URL to the private direct Neon connection URL. Set DB_SSLMODE=require and retain the TLS setting in the URL. Use a dedicated staging role that owns the staging database and can run migrations.
- Set GOOGLE_CLIENT_IDS and GOOGLE_PRESENTER_CLIENT_IDS for the approved mobile build. Flutter's Google exchange uses a public client ID and requires no Google client secret.
- Keep dating discovery, matching, private messaging, voice notes, push, notifications and community rooms disabled until the respective staging tests are approved. Enable Reverb only for the controlled chat test described below.

Run php artisan migrate --force from an authorized Render shell or pre-deploy command after confirming the hosted staging database. The migrations populate the dating intention and interest catalogs. Prefer a pre-deploy command where the selected plan supports it. For plans without a shell or pre-deploy command, set RUN_DATABASE_MIGRATIONS=true for the first deployment after confirming the database target. Remove that variable after migrations succeed. Health confirms boot and routing. An authenticated smoke test must separately confirm database connectivity and Google sign-in.

Profile and dating photos use the database. Feed and voice media use local private disks. Render's default filesystem is ephemeral, so attach persistent storage for media before relying on it across deploys. For a persistent web disk, mount /var/www/html/storage/app and ensure www-data can write there. Voice remains gated.

## Remote Android test build

Build a separately named GistKora APK with API_BASE_URL set to the Render HTTPS origin plus /api/v1 and the approved GOOGLE_SERVER_CLIENT_ID. Use a signer whose SHA-1 is registered for the Android OAuth client. Verify the app on Wi-Fi or mobile data with USB disconnected before sharing it. A locally configured USB-only APK points to the developer PC and is unsuitable for remote testing.


## Reverb for the remote chat test

The Docker image can run Reverb alongside Apache on a single Render service. Apache exposes only the WebSocket endpoint at `/app/` and sends it to a loopback Reverb listener. Laravel publishes to Reverb directly on loopback. Render handles public TLS. The private channel broadcasts an empty change signal. Flutter then reads the inbox or history over the authenticated API. The inline broadcast runs after commit with a short timeout and leaves the polling fallback available.

After the backend build containing Reverb support is deployed, use these Render environment variables for the controlled test:

| Variable | Value |
| --- | --- |
| `PRIVATE_MESSAGING_ENABLED` | `true` |
| `PRIVATE_MESSAGING_REALTIME_ENABLED` | `true` |
| `REVERB_APP_ID` | A dedicated staging identifier |
| `REVERB_APP_KEY` | A dedicated public staging key using letters, digits, hyphens or underscores |
| `REVERB_APP_SECRET` | A newly generated private secret for Render only |
| `REVERB_ALLOWED_ORIGINS` | The staging hostname without a scheme or path |

Build the staging APK with `REVERB_WS_URL=wss://gistkora-staging.onrender.com` and the matching public `REVERB_APP_KEY` in addition to the HTTPS API URL and Google client ID. Only the public key belongs in the APK. Use separate test accounts and an accepted social connection. Verify new messages and receipts, private channel denial for the other account, network recovery, sign-out, and the polling fallback. Set `IN_APP_NOTIFICATIONS_ENABLED=true` on Render to test the notification inbox and foreground sound. The image includes FFmpeg and ffprobe for voice notes. Keep voice disabled until a private persistent disk or an equivalent private storage configuration is ready. Push stays disabled for this test.


## Android background push on staging

Keep push disabled until the Android Firebase build and this backend revision are deployed. Configure the Firebase project ID in `FIREBASE_PROJECT_ID` and store the service-account JSON under Render Secret Files. Set `FIREBASE_CREDENTIALS_PATH` to that file under `/etc/secrets`. Laravel and the worker run as `www-data`, which needs read access to the file. Use `QUEUE_CONNECTION=database`, keep `DB_QUEUE_RETRY_AFTER` greater than 75 seconds, and enable `IN_APP_NOTIFICATIONS_ENABLED`.

When `PUSH_NOTIFICATIONS_ENABLED=true`, the startup script launches a database worker scoped to `push-notifications`. Android users opt in through Home ? Notifications ? Phone alerts. Verify with two connected test accounts by putting the recipient app in the background, then sending one test message. The Android alert contains a generic notification label. After opening the app, the inbox reads the authorized details from Laravel.
