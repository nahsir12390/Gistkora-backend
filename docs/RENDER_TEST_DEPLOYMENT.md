# Render test deployment

Deploy the backend development branch as a Render Docker Web Service. Use an empty Neon PostgreSQL database for this test environment. Keep the existing XAMPP database and local .env for development. Create the Neon project as gistkora-staging with only PostgreSQL enabled. Choose the same region as Render where available. In Neon Connect, select your staging database and copy its direct connection URL with pooling turned off. Keep that URL in Render environment settings.

## Render settings

- Repository and branch are Gistkora-backend and fix/dating-demographics.
- Runtime is Docker, Dockerfile path is ./Dockerfile, and health check is /api/v1/health.
- Set APP_ENV=production, APP_DEBUG=false, and APP_URL to the Render HTTPS origin.
- Generate a new APP_KEY privately and set it on Render. Keep it stable across deployments.
- Set DB_CONNECTION=pgsql and DB_URL to the private direct Neon connection URL. Set DB_SSLMODE=require and retain the TLS setting in the URL. Use a dedicated staging role that owns the staging database and can run migrations.
- Set GOOGLE_CLIENT_IDS and GOOGLE_PRESENTER_CLIENT_IDS for the approved mobile build. Flutter's Google exchange uses a public client ID and requires no Google client secret.
- Keep dating discovery, matching, private messaging, voice notes, push, notifications and community rooms disabled until the respective staging tests are approved. Leave Reverb and worker deployment out of the initial staging service.

Run php artisan migrate --force from an authorized Render shell or pre-deploy command after confirming the hosted staging database. The migrations populate the dating intention and interest catalogs. Prefer a pre-deploy command where the selected plan supports it. For plans without a shell or pre-deploy command, set RUN_DATABASE_MIGRATIONS=true for the first deployment after confirming the database target. Remove that variable after migrations succeed. Health confirms boot and routing. An authenticated smoke test must separately confirm database connectivity and Google sign-in.

Profile and dating photos use the database. Feed and voice media use local private disks. Render's default filesystem is ephemeral, so attach persistent storage for media before relying on it across deploys. For a persistent web disk, mount /var/www/html/storage/app and ensure www-data can write there. Voice remains gated.

## Remote Android test build

Build a separately named GistKora APK with API_BASE_URL set to the Render HTTPS origin plus /api/v1 and the approved GOOGLE_SERVER_CLIENT_ID. Use a signer whose SHA-1 is registered for the Android OAuth client. Verify the app on Wi-Fi or mobile data with USB disconnected before sharing it. A locally configured USB-only APK points to the developer PC and is unsuitable for remote testing.
