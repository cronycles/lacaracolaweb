# Production Deploy Guide - SupportHost cPanel

This guide documents the production deploy setup for lacaracolaweb on SupportHost, with main domain lacaracolaandora.com.

## Current production context

- Domain: lacaracolaandora.com
- Hosting: SupportHost (cPanel)
- cPanel user: lacaraco
- Server IP: 65.108.143.244
- Deploy trigger: push to main
- SSL: AutoSSL / Let's Encrypt on apex and www
- Cloudflare: proxy on apex/www after SSL verification, technical records on DNS only
- Cloudflare may prepend a managed robots.txt section; after robots.txt changes, purge the
  Cloudflare cache for `/robots.txt` or disable the managed robots.txt feature so the origin
  file is served unchanged.
- MySQL DB: lacaraco_lacaracolaweb
- MySQL user: lacaraco_cronycles

## Deploy architecture

Because the main domain document root is public_html, Laravel app files are deployed outside web root.

- Full Laravel app: /home/lacaraco/lacaracola-app
- Public assets copied to: /home/lacaraco/public_html
- public_html/index.php bootstraps the external app
- Storage remains outside public_html
- Symlink: public_html/storage -> /home/lacaraco/lacaracola-app/storage/app/public

## Repository deploy files

- .github/workflows/deploy.yml
- .cpanel.yml
- scripts/deploy.sh

## Isolated staging environment

Staging is a separate application at `https://stage.lacaracolaandora.com`; never deploy it
through the production `main` workflow or point it at the production database. The cPanel
staging database and user are `lacaraco_bookingstage` and
`lacaraco_lacaraco_stageapp`; use the database host shown by cPanel.

Set `APP_ENV=staging`, `APP_DEBUG=false`, and the exact HTTPS staging URL in the staging
`.env`; generate a separate `APP_KEY` for staging and keep `SESSION_DOMAIN` unset or
limited to the staging hostname. Staging cookies default to Secure; do not override
`SESSION_SECURE_COOKIE=false`. Configure `STAGING_ACCESS_USERNAME` and a randomly generated
`STAGING_ACCESS_PASSWORD` (at least 20 characters), plus `STAGING_ALLOWED_DB_HOST`,
`STAGING_ALLOWED_DB_NAME`, and `STAGING_ALLOWED_DB_USERNAME` to match only the staging
MySQL connection. These values are checked during application startup; mismatches stop
the app rather than falling back to another environment. Database-backed sessions,
cache, and queue must use that staging connection; do not point them at production Redis
or a remote production queue.

Choose a protected online test-inbox provider before configuring email; leave `MAIL_URL`
unset. Set
`MAIL_MAILER=smtp`, its staging-only SMTP host and credentials, `STAGING_MAIL_HOST` to
that same host, and `STAGING_MAIL_SINK` to the inbox address. All outgoing mail is
rewritten to that address and its original CC/BCC recipients are removed. Do not use the
production mail host or property contact address as the sink.

Use only `STRIPE_MODE=test`, `pk_test_...`, `sk_test_...`, and the test endpoint's
`whsec_...` secret. Leave production credentials and live integrations unset:
Google Calendar push, Telegram, Alloggiati Web, calendar export, and newsletter delivery
are disabled or rejected in staging. Local filesystem storage is required.

The global staging gate requires HTTPS and HTTP Basic Authentication for every app route.
Only `POST /api/stripe/webhook` bypasses Basic Auth; the controller still requires a valid
Stripe signature. The staging scheduler omits Telegram reminders and external/Google
calendar sync, while payment reconciliation and safe email jobs remain available. Do not
deploy until the staging hostname has a valid certificate and the test inbox is configured.

## Required setup in Cloudflare and cPanel

### Cloudflare

- Point domain nameservers to Cloudflare.
- A record for apex (@) to 65.108.143.244.
- CNAME for www to @.
- Start with DNS only during first SSL setup.

### PHP in cPanel

- Use PHP 8.4.27 or later in the 8.4 branch to include fixes for CVE-2026-109618 and CVE-2026-109619; use the latest available security release.
- Enable required extensions:
    - pdo_mysql
    - mysqli
    - mbstring
    - openssl
    - fileinfo
    - tokenizer
    - xml
    - ctype
    - json
    - bcmath

### MySQL in cPanel

- Create DB: lacaraco_lacaracolaweb
- Create user: lacaraco_cronycles
- Assign all privileges to the DB user.

### Git repository in cPanel

- Use Git Version Control and clone:
    - https://github.com/cronycles/lacaracolaweb.git
- Suggested repository path:
    - /home/lacaraco/repositories/lacaracolaweb
- Run first update from remote.

## Important paths

- Repository on server: /home/lacaraco/repositories/lacaracolaweb
- Deployed Laravel app: /home/lacaraco/lacaracola-app
- Web root: /home/lacaraco/public_html

## Read-only access to the production database (local analysis/debugging)

The production MySQL DB is not reachable directly; it's only reachable through an SSH tunnel. There is no local Docker DB mirroring production — `.env` (local, mysql driver) is preconfigured to point at the tunnel's local port.

- Print the exact tunnel/app commands: `npm run start:dbprod -- --print`
- Tunnel only (no local app/vite, e.g. to run `php artisan tinker` against production data):
  ```
  ssh -o ExitOnForwardFailure=yes -i ~/.ssh/id_rsa_supporthost -p 2299 -L 3307:localhost:3306 lacaraco@65.108.143.244 -N
  ```
- With the tunnel open, `php artisan tinker` / `php artisan migrate` in this repo operate on the **production** DB (`.env` → `DB_HOST=127.0.0.1`, `DB_PORT=3307`, `DB_DATABASE=lacaraco_lacaracolaweb`).
- Treat this as production: read-only queries are safe to run freely; **always confirm with the project owner before writing data, changing schema, or running migrations** through this tunnel.
- Close the SSH tunnel (kill the terminal) when done.
- For local development without touching production data, use `npm run start:local` instead (`.env.local`, SQLite).

## Production environment file

The production .env is not in Git. Keep it at:

- /home/lacaraco/lacaracola-app/.env

Minimum recommended keys:

```env
APP_NAME="La Caracola"
APP_ENV=production
APP_DEBUG=false
APP_KEY=base64:GENERATED_KEY
APP_URL=https://lacaracolaandora.com

APP_LOCALE=it
APP_FALLBACK_LOCALE=it

LOG_CHANNEL=stack
LOG_LEVEL=error

DB_CONNECTION=mysql
DB_HOST=localhost
DB_PORT=3306
DB_DATABASE=lacaraco_lacaracolaweb
DB_USERNAME=lacaraco_cronycles
DB_PASSWORD=YOUR_DB_PASSWORD

SESSION_DRIVER=database
CACHE_STORE=database
QUEUE_CONNECTION=database

MAIL_MAILER=smtp
MAIL_HOST=YOUR_SMTP_HOST
MAIL_PORT=587
MAIL_USERNAME=YOUR_SMTP_USER
MAIL_PASSWORD=YOUR_SMTP_PASSWORD
MAIL_ENCRYPTION=tls
MAIL_FROM_ADDRESS=info@lacaracolaandora.com
MAIL_FROM_NAME="La Caracola"

ADMIN_EMAIL=YOUR_ADMIN_EMAIL
ADMIN_PASSWORD=YOUR_ADMIN_PASSWORD

# Telegram Bot (optional — omit if not using notifications)
TELEGRAM_BOT_TOKEN=YOUR_BOT_TOKEN
TELEGRAM_WEBHOOK_SECRET=YOUR_RANDOM_SECRET

# External iCalendar synchronization
# Generate a long random token; keep it secret because it grants read access to blocked dates.
CALENDAR_EXPORT_TOKEN=YOUR_LONG_RANDOM_TOKEN
CALENDAR_TIMEZONE=Europe/Rome
CALENDAR_HTTP_TIMEOUT=10
APP_TIMEZONE=Europe/Rome
```

## APP_KEY generation

With cPanel terminal:

```bash
cd /home/lacaraco/repositories/lacaracolaweb
php artisan key:generate --show
```

Or generate locally if needed.

## GitHub Actions secrets

Configure these in repository Actions secrets:

- CPANEL_HOST (direct cPanel hostname or server IP, for example `65.108.143.244`; do not use the Cloudflare-proxied public domain)
- CPANEL_USER (lacaraco)
- CPANEL_TOKEN (API token from cPanel)
- CPANEL_REPOSITORY_ROOT (/home/lacaraco/repositories/lacaracolaweb)

## cPanel API token creation

- Open Manage API Tokens in cPanel.
- Create token (for example: github-deploy).
- Save token value in GitHub as CPANEL_TOKEN.

## First deploy checklist

Before first automatic deploy, ensure these exist:

- /home/lacaraco/lacaracola-app
- /home/lacaraco/lacaracola-app/storage/\*
- /home/lacaraco/lacaracola-app/bootstrap/cache
- /home/lacaraco/lacaracola-app/.env

Then push to main. The workflow calls cPanel and runs scripts/deploy.sh via .cpanel.yml.

Default behavior is copy-only deploy (no artisan tasks) unless server enables:

```bash
CPANEL_RUN_ARTISAN=1
```

## Current operational note

In current production, server environment is configured so artisan tasks can run during deploy when CPANEL_RUN_ARTISAN=1 is active.
That means migrations may run automatically on push.

If deploy falls back to copy-only, check CPANEL_RUN_ARTISAN before running manual migrations.

## Migrations

In this setup, you do not generate SQL files manually.

If automatic migrations are not applied, fallback manual flow:

```bash
cd ~/lacaracola-app
php artisan migrate --force
```

Admin seeder fallback:

```bash
php artisan db:seed --class=AdminUserSeeder --force
```

## Laravel Scheduler — cPanel Cron Job

The Laravel scheduler must be triggered every minute by a system cron job.
Without this, scheduled commands (including Telegram reminders and the external calendar sync every 15 minutes) never run.

In cPanel → **Cron Jobs**, add the following entry (every minute):

```
* * * * * /opt/cpanel/ea-php84/root/usr/bin/php /home/lacaraco/lacaracola-app/artisan schedule:run >> /dev/null 2>&1
```

To verify the scheduler is working, run manually from the cPanel terminal:

```bash
cd /home/lacaraco/lacaracola-app
php artisan schedule:run --verbose
```

The same every-minute scheduler runs `payments:reconcile` and `payments:alerts`. Reconciliation and payment alerts must remain scheduled while any Stripe attempts or unresolved payment records exist, even if new Stripe offers are disabled.

### Stripe webhook and payment operations

Keep Stripe disabled until the owner has approved live activation and the readiness checks in the backend guide are satisfied. Use only test-mode keys for tests; never put credentials in the repository, support tickets, command output, or logs.

For an explicitly approved environment, configure these variables in `/home/lacaraco/lacaracola-app/.env`:

```env
STRIPE_MODE=live
STRIPE_KEY=pk_live_...
STRIPE_SECRET=sk_live_...
STRIPE_WEBHOOK_SECRET=whsec_...
```

Use the matching `test` prefixes and a test webhook secret for a test environment. In Stripe Dashboard, create an endpoint for that same mode at:

```text
https://lacaracolaandora.com/api/stripe/webhook
```

Subscribe the endpoint to the implemented checkout/payment events (`checkout.session.completed`, `checkout.session.async_payment_succeeded`, `checkout.session.async_payment_failed`, `checkout.session.expired`, and `payment_intent.succeeded`, `payment_intent.payment_failed`, `payment_intent.processing`, `payment_intent.requires_action`, `payment_intent.canceled`), plus `charge.refunded`, `refund.created`, `refund.updated`, `refund.failed`, `charge.dispute.created`, `charge.dispute.updated`, and `charge.dispute.closed`. Copy that endpoint's signing secret, not an API key, into `STRIPE_WEBHOOK_SECRET`. Test and live endpoints have different secrets.

After an environment change, clear and rebuild Laravel's config cache:

```bash
cd /home/lacaraco/lacaracola-app
php artisan optimize:clear
php artisan config:cache
```

The existing every-minute cron is the only required scheduler entry. It runs both payment commands; do not add duplicate payment or `schedule:run` cron entries. For a signed test delivery, use Stripe Dashboard's webhook test/resend action for the matching mode.

#### Payment event recovery

- For a Stripe delivery with a non-2xx response, inspect the Laravel log for the provider error code, correct the environment/webhook configuration, then retry the event from Stripe Dashboard. Invalid signatures/payloads return 400; missing webhook configuration returns 503. Do not copy raw webhook payloads or signing secrets into logs or tickets.
- A 200 means the event was durably accepted or was already recorded; it does not mean the booking was paid. `payments:reconcile` checks the provider's authoritative state every minute and recovers missing/delayed events, processing attempts, and eligible early events. It also refreshes paid attempts' financial details daily.
- Inspect unresolved items at `/admin/avvisi-pagamenti` with a `view_accounting` account. `received` events and recoverable `review` cases are retried by reconciliation. Identity, amount, account, mode, unsupported-event, and other persistent mismatches remain for investigation; do not edit inbox rows or mark a booking paid manually. Keep uncertain payments blocked until provider state is verified or the authorized owner completes the explicit cancellation-risk flow.
- Failed email/Telegram alert deliveries are retained in the outbox, retried with backoff, and can be manually retried from the same admin page. Telegram alerts are only queued when the bot token and enabled recipient chat IDs are configured.

#### Refunds and accounting

Initiate refunds manually in Stripe Dashboard; the application does not issue automatic refunds. The webhook and scheduled financial reconciliation update the refund/dispute history. Only a provider-confirmed successful refund with a timestamp appears as a dated negative income movement. It is included in the tax declaration only when the booking's income tax flag is enabled. Stripe fees are separate expenses when known; unavailable fee/net values remain pending. The original booking receipt stays gross and is not rewritten as net or reduced by a refund; parking, cleaning, and linen payment flags remain separate. Disputes are visible for review but are not automatically treated as refunds or expenses.

### External iCalendar setup and operations

1. Set `CALENDAR_EXPORT_TOKEN` in the production `.env` to a high-entropy secret and run `php artisan config:clear` after deployment. The public export URL is `https://lacaracolaandora.com/api/calendar/TOKEN/export.ics`; it intentionally contains generic blocked dates only. Do not publish the URL or token. The old `/api/calendar/export.ics?t=TOKEN` and `/api/calendar/export?t=TOKEN` paths remain available for compatibility.
2. In Admin -> Impostazioni, paste the iCalendar URL for each desired provider and enable it. Use `Sincronizza` to verify the first import; the scheduled `calendar:sync-external` command then runs every 15 minutes through the existing every-minute cron.
3. Investigate a Settings error before trusting new availability. The latest valid external events intentionally remain active after HTTP or parse failures to avoid double bookings. A provider's valid empty calendar is a successful synchronization and clears its retained events.
4. For server diagnostics, run `php artisan calendar:sync-external --provider=airbnb` or `php artisan calendar:sync-external`; provider errors are printed to the console and stored as the latest provider error.
5. Booking.com rejects our self-hosted export URL (step 1) with a generic `BAD_REQUEST` even when the feed is valid RFC5545 — it does not accept iCal URLs on a private/unrecognized domain. Workaround: `GoogleCalendarPushService` / `calendar:push-google` (scheduled every 15 min, same cron as above, no extra cron entry needed) pushes the same blocked periods into a Google Calendar via the Calendar API (service account auth), reconciled idempotently by `iCalUID` and tagged with a private extended property so it never touches unrelated events on that calendar. Setup:
   - Google Cloud Console: enable the Calendar API, create a Service Account, download its JSON key.
   - Upload the JSON key to `storage/app/private/google-calendar-credentials.json` on the server (non-web-accessible, already git-ignored).
   - Create/choose a Google Calendar, share it with the service account's email with "Make changes to events" permission, and set in production `.env`: `GOOGLE_CALENDAR_PUSH_ENABLED=true`, `GOOGLE_CALENDAR_ID=<calendar id>` (optionally `GOOGLE_CALENDAR_CREDENTIALS_PATH` to override the default path), then `php artisan config:clear`.
   - Paste that Google Calendar's "secret address in iCal format" (not our own export URL) into Booking.com/Airbnb/HomeToGo's calendar-sync field.
   - `google/apiclient` lives under `vendor/`, which is git-tracked in this repo (deploy = file copy, no `composer install` on the server) — always commit `vendor/` changes together with `composer.json`/`composer.lock`.

## SSL and HTTPS

After DNS points to SupportHost:

1. Open SSL/TLS Status in cPanel.
2. Run AutoSSL.
3. Confirm certificates for apex and www.
4. Re-enable Cloudflare proxy after SSL confirmation.

## SMTP production example

```env
MAIL_MAILER=smtp
MAIL_HOST=mail.lacaracolaandora.com
MAIL_PORT=465
MAIL_USERNAME=info@lacaracolaandora.com
MAIL_PASSWORD=YOUR_MAILBOX_PASSWORD
MAIL_ENCRYPTION=ssl
MAIL_FROM_ADDRESS=info@lacaracolaandora.com
MAIL_FROM_NAME="La Caracola"
```

Quick terminal test:

```bash
php -r "require '/home/lacaraco/lacaracola-app/vendor/autoload.php'; $app = require '/home/lacaraco/lacaracola-app/bootstrap/app.php'; $kernel = $app->make(Illuminate\Contracts\Console\Kernel::class); $kernel->bootstrap(); Illuminate\Support\Facades\Mail::raw('Test SMTP La Caracola', function ($message) { $message->to('info@lacaracolaandora.com')->subject('Test SMTP La Caracola'); }); echo 'MAIL SENT';"
```

## Post-deploy checks

1. Open https://lacaracolaandora.com
2. Confirm CSS/JS assets load
3. Test admin login
4. Test booking form
5. Open https://lacaracolaandora.com/robots.txt and confirm it contains the sitemap directive and no global `Disallow: /`
6. Open https://lacaracolaandora.com/sitemap.xml and confirm it returns HTTP 200 with valid XML and localized public URLs
7. Check storage/logs/laravel.log for errors

## Telegram Bot setup

After first deploy with `TELEGRAM_BOT_TOKEN` configured:

1. **Register the webhook** with Telegram (once per environment):

```bash
curl -X POST "https://api.telegram.org/bot<YOUR_TOKEN>/setWebhook" \
  -d "url=https://lacaracolaandora.com/api/telegram/webhook/<YOUR_WEBHOOK_SECRET>"
```

2. **Discover recipient `chat_id`s**: Share the bot link `https://t.me/LaCaracolaAndoraBot` with each user. Ask them to send any message to the bot.

3. **Read the log**: After each message, check `storage/logs/telegram.log` for a `Telegram message` entry containing the `chat_id`.

4. **Save the `chat_id`**: In the admin panel under **Gestione Utenti**, edit the user and paste their `chat_id` in the **Telegram Chat ID** field. Save.

From that point the user will receive all Telegram notifications automatically.

### Scheduled reminders

The daily reminder command (`telegram:send-reminders`) runs via the Laravel scheduler — no separate cron entry needed. It's covered by the single every-minute cron job already set up in [Laravel Scheduler — cPanel Cron Job](#laravel-scheduler--cpanel-cron-job) above. Do not add a second `schedule:run` cron entry (e.g. a once-daily one): it would be redundant and could cause `dailyAt()`/`yearlyOn()` jobs to be missed if it doesn't run at the exact due minute.

## Troubleshooting

### 500 Internal Server Error

Check:

- .env exists at /home/lacaraco/lacaracola-app/.env
- MySQL credentials are correct
- DB_CONNECTION=mysql is set explicitly
- Required PHP extensions are enabled
- Laravel logs in storage/logs/laravel.log

### GitHub Actions fails with 401

- cPanel token is wrong or expired.

### route_locale not found

- Ensure global function is defined in app/helpers.php without namespace.
- Keep helper class in app/Support/RouteHelper.php.
- Ensure composer autoload.files includes app/helpers.php.

### NameError null in workflow

- Fix JSON parsing flow in deploy workflow: avoid stdin collision between heredoc blocks.
- Use environment variable body passing approach.

### MySQL access denied

- Verify DB user is attached to DB in cPanel.
- Verify DB password formatting in .env.
- Use DB_HOST=localhost on shared hosting.

### App uses SQLite unexpectedly

- Ensure DB_CONNECTION=mysql is set in .env.

### SSH key rotation after setup sharing

If a private key or passphrase was exposed during setup:

- Treat the key as compromised.
- Generate a new key and authorize it in cPanel.
- Verify access with the new key.
- Remove old key from cPanel and local machine.

### Deploy updates repo but site does not change

- Verify CPANEL_REPOSITORY_ROOT points to the expected repository.
- Verify .cpanel.yml exists on server repository copy.
- Verify GitHub Actions run completed successfully.

## Booking import status

IMAP/email automatic ingestion was decommissioned on 2026-04-01.

- Do not configure IMAP\_\* variables in .env.
- No emails:parse-bookings command is required.
- Admin sections for email ingestion/logs were removed.

Current integration path is manual Interhome PDF import in admin.

### Manual Interhome PDF import flow

1. Open admin/prenotazioni/import-pdf
2. Upload exported Interhome PDF
3. Review dry-run preview (new vs duplicate)
4. Confirm import to create only new bookings
