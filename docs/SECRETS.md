# Secrets and settings

<!-- GENERATED from wp-content/plugins/aquest/src/SecretRegistry.php by tools/secrets-doc.php --write. Do not edit by hand; preflight fails when this file is stale. -->

Every secret and setting that production artaquest.com reads, grouped by purpose. The same definitions drive the **wp-admin → AQ Security** page (descriptions, groups) and the `ops.secrets` health check.

## How it works

- **Define** — `src/SecretRegistry.php`: name, group, tier, purpose, who reads it, where to get or rotate it, what breaks without it, and its old names.
- **Resolve** — `Secrets::get('NAME')` reads the encrypted vault first, then the environment, then a `wp-config.php` constant. Asking for an old name, or storing under one, still works.
- **Store** — `src/Vault.php`: the encrypted vault file (`wp-content/aq-vault.php`, libsodium, keyed from `AUTH_KEY`/`AUTH_SALT`) and the AQ Security page. Values are write-only: the page shows set/unset, source, age and the last 4 characters, never a value. The one exception is the six Neon Google password rows (`NEON_GOOGLE_U0_PASSWORD` to `NEON_GOOGLE_U5_PASSWORD`), which an administrator can Copy or Reveal on request; the value is fetched by an audited, rate-limited admin-ajax call and is never in the page HTML. The database is public, so a secret never goes in it.
- **Watch** — `src/Watchdog.php`: compromised flags, vault-file changes, the leak sweep of public options, honeypot traps, and the audit log (no age-based rotation-due alarms).

**Adding a key:** add it to `SecretRegistry::KEYS`, read it with `Secrets::get`, run `tools/secrets-doc.php --write`. Only list a name that production code reads — a local script reads its own environment variable. No `AQ_` prefix.

## Rotation policy

Major credentials (Stripe secret + webhook secret, ACS connection, SMTP password, Titan password, both R2 keys, Cloudflare API token) rotate **once a year, together, on the Foundation T2 tax filing date** (typically **30 June**, six months after the 31 December year end). The reminder lives **outside** AQ Security (an external yearly reminder) — this page and Watchdog do **not** raise staggered 90-day (or other interval) rotation-due alarms from age.

| Tier | Clock | For |
|---|---|---|
| critical | annual (T2 filing date) | moves money, sends mail as us, or writes our storage/Cloudflare account |
| standard | annual (same reminder) | one bot, one route, or one integration |
| low | annual (same reminder) | a narrow token that only publishes our own public work or reads public data |
| none | — | not a credential: identifiers, addresses, endpoints, publishable keys, flags |

Still rotate **immediately** when a value may have been exposed (use **Flag leaked** on the page first). To rotate: create the new value at the issuer, paste it into **Rotate** on AQ Security, check the feature works, then revoke the old value at the issuer.

**Need:** `required` = the health check fails without it; `optional` = the feature is off without it; a NAME = either this or that one is enough.

## Summary

| Name | Group | Tier | Rotation | Need | Old name |
|---|---|---|---|---|---|
| `STRIPE_SECRET_KEY` | Payments | critical | annual | required | — |
| `STRIPE_WEBHOOK_SECRET` | Payments | critical | annual | required | — |
| `STRIPE_PUBLISHABLE_KEY` | Payments | none | — | required | — |
| `MAIL_ACS_CONNECTION` | Email | critical | annual | or `MAIL_SMTP_PASSWORD` | `AQ_ACS_EMAIL_CONNECTION` |
| `MAIL_ACS_SENDER` | Email | none | — | optional | `AQ_ACS_EMAIL_SENDER` |
| `MAIL_SMTP_PASSWORD` | Email | critical | annual | or `MAIL_ACS_CONNECTION` | `SMTP_PASS` |
| `MAIL_SMTP_HOST` | Email | none | — | optional | `SMTP_HOST` |
| `MAIL_SMTP_PORT` | Email | none | — | optional | `SMTP_PORT` |
| `MAIL_SMTP_USER` | Email | none | — | optional | `SMTP_USER` |
| `MAIL_TITAN_PASSWORD` | Email | critical | annual | optional | `TITAN_PASSWORD` |
| `MAIL_ALERTS_TO` | Email | none | — | optional | `OPERATOR_EMAIL` |
| `CLOUDFLARE_ACCOUNT_ID` | Cloudflare | none | — | optional | `AQ_R2_ACCOUNT` |
| `R2_BUCKET` | Cloudflare | none | — | optional | `AQ_R2_BUCKET` |
| `R2_ACCESS_KEY_ID` | Cloudflare | critical | annual | optional | `AQ_R2_KEY` |
| `R2_SECRET_ACCESS_KEY` | Cloudflare | critical | annual | optional | `AQ_R2_SECRET` |
| `MEDIA_CDN_URL` | Cloudflare | none | — | optional | `AQ_MEDIA_CDN` |
| `CLOUDFLARE_API_TOKEN` | Cloudflare | critical | annual | optional | `AQ_CF_API_TOKEN` |
| `CALLS_TURN_KEY_ID` | Calls | none | — | optional | `AQ_CF_TURN_KEY_ID` |
| `CALLS_TURN_KEY_TOKEN` | Calls | standard | annual | optional | `AQ_CF_TURN_KEY_TOKEN` |
| `CALLS_TURN_URLS` | Calls | none | — | optional | `AQ_TURN_URLS` |
| `CALLS_TURN_USER` | Calls | none | — | optional | `AQ_TURN_USER` |
| `CALLS_TURN_PASSWORD` | Calls | standard | annual | optional | `AQ_TURN_PASS` |
| `CAST_LIVE_RELAY_URL` | Calls | none | — | optional | — |
| `CAST_LIVE_RELAY_SECRET` | Calls | standard | annual | optional | — |
| `ARTACAST_RELAY_TOKEN` | Calls | standard | annual | optional | — |
| `CAST_RELAY_AZ_TENANT` | Calls | none | — | optional | — |
| `CAST_RELAY_AZ_CLIENT_ID` | Calls | none | — | optional | — |
| `CAST_RELAY_AZ_CLIENT_SECRET` | Calls | standard | annual | optional | — |
| `CAST_RELAY_AZ_SUBSCRIPTION` | Calls | none | — | optional | — |
| `CAST_RELAY_AZ_RG` | Calls | none | — | optional | — |
| `CAST_RELAY_AZ_VM` | Calls | none | — | optional | — |
| `CAST_RELAY_OPS_AZ_CLIENT_ID` | Calls | none | — | optional | — |
| `CAST_RELAY_OPS_AZ_CLIENT_SECRET` | Calls | standard | annual | optional | — |
| `GOOGLE_SIGNIN_CLIENT_ID` | Google | none | — | required | `GOOGLE_OAUTH_CLIENT_ID` |
| `YOUTUBE_SERVICE_ACCOUNT_JSON` | Google | standard | annual | or `YOUTUBE_API_KEY` | `YOUTUBE_SA_JSON` |
| `YOUTUBE_LIVE_CLIENT_ID` | Google | none | — | optional | — |
| `YOUTUBE_LIVE_CLIENT_SECRET` | Google | standard | annual | optional | — |
| `YOUTUBE_LIVE_REFRESH_TOKEN` | Google | standard | annual | optional | — |
| `YOUTUBE_API_KEY` | Google | low | annual | or `YOUTUBE_SERVICE_ACCOUNT_JSON` | — |
| `DRIVE_ARCHIVE_SERVICE_ACCOUNT_JSON` | Google | standard | annual | optional | — |
| `DRIVE_ARCHIVE_FOLDER_ID` | Google | none | — | optional | — |
| `DRIVE_ARCHIVE_FAIL_MODE` | Google | none | — | optional | — |
| `KAGGLE_TOKEN` | Integrations | low | annual | optional | — |
| `KAGGLE_API_KEY` | Integrations | standard | annual | optional | `KAGGLE_KEY` |
| `KAGGLE_USERNAME` | Integrations | none | — | optional | — |
| `GITHUB_GIST_TOKEN` | Integrations | low | annual | optional | — |
| `ZENODO_TOKEN` | Integrations | low | annual | optional | — |
| `INSTAGRAM_APP_ID` | Integrations | none | — | optional | — |
| `INSTAGRAM_APP_SECRET` | Integrations | standard | annual | optional | — |
| `X_BEARER_TOKEN` | Feeds | low | annual | optional | — |
| `REDDIT_CLIENT_ID` | Feeds | none | — | optional | — |
| `REDDIT_CLIENT_SECRET` | Feeds | low | annual | optional | — |
| `IG_ACCESS_TOKEN` | Feeds | low | annual | optional | — |
| `IG_USER_ID` | Feeds | none | — | optional | — |
| `LINKEDIN_ACCESS_TOKEN` | Feeds | low | annual | optional | — |
| `YOUTUBE_ARTAQUEST_CLIENT_ID` | Social publishing | none | — | optional | — |
| `YOUTUBE_ARTAQUEST_CLIENT_SECRET` | Social publishing | standard | annual | optional | — |
| `YOUTUBE_ARTAQUEST_REFRESH_TOKEN` | Social publishing | standard | annual | optional | — |
| `IG_PUBLISH_ACCESS_TOKEN` | Social publishing | standard | annual | optional | — |
| `FB_PAGE_ID` | Social publishing | none | — | optional | — |
| `FB_PAGE_ACCESS_TOKEN` | Social publishing | standard | annual | optional | — |
| `X_PUBLISH_ACCESS_TOKEN` | Social publishing | standard | annual | optional | — |
| `X_PUBLISH_CLIENT_ID` | Social publishing | none | — | optional | — |
| `X_PUBLISH_CLIENT_SECRET` | Social publishing | standard | annual | optional | — |
| `X_PUBLISH_REFRESH_TOKEN` | Social publishing | standard | annual | optional | — |
| `BLUESKY_HANDLE` | Social publishing | none | — | optional | — |
| `BLUESKY_APP_PASSWORD` | Social publishing | standard | annual | optional | — |
| `TIKTOK_ACCESS_TOKEN` | Social publishing | standard | annual | optional | — |
| `TIKTOK_CLIENT_KEY` | Social publishing | none | — | optional | — |
| `TIKTOK_CLIENT_SECRET` | Social publishing | standard | annual | optional | — |
| `TIKTOK_REFRESH_TOKEN` | Social publishing | standard | annual | optional | — |
| `SOUNDCLOUD_ACCESS_TOKEN` | Social publishing | standard | annual | optional | — |
| `SOUNDCLOUD_CLIENT_ID` | Social publishing | none | — | optional | — |
| `SOUNDCLOUD_CLIENT_SECRET` | Social publishing | standard | annual | optional | — |
| `SOUNDCLOUD_REFRESH_TOKEN` | Social publishing | standard | annual | optional | — |
| `LINKEDIN_ORG_URN` | Social publishing | none | — | optional | — |
| `LINKEDIN_PUBLISH_ACCESS_TOKEN` | Social publishing | standard | annual | optional | — |
| `BOT_ARTA_TOKEN` | Bot tokens | standard | annual | optional | `AQ_ARTA_REPLY_TOKEN` |
| `BOT_ARTAMAIL_TOKEN` | Bot tokens | standard | annual | optional | `AQ_ARTAMAIL_TOKEN` |
| `MCP_NEON_TOKEN_HASHES` | Bot tokens | standard | annual | optional | — |
| `GITHUB_MCP_TOKEN` | Bot tokens | standard | annual | optional | — |
| `BOT_ARTASEARCH_TOKEN` | Bot tokens | standard | annual | optional | `AQ_ALUMNI_INGEST_TOKEN` |
| `BOT_WORKER_TOKEN` | Bot tokens | standard | annual | optional | `AQ_WORKER_TOKEN` |
| `ARTA_RELAY_SECRET` | Arta relay | standard | annual | optional | `AQ_TURN_SECRET` |
| `ARTA_RELAY_URL` | Arta relay | none | — | optional | `AQ_TURN_URL` |
| `ARTA_TOOLS_URL` | Arta relay | none | — | optional | `AQ_TURN_URL_TOOLS` |
| `ARTA_TOOLS_URL_LOW` | Arta relay | none | — | optional | — |
| `ARTA_TOOLS_URL_MEDIUM` | Arta relay | none | — | optional | — |
| `ARTA_TOOLS_URL_HIGH` | Arta relay | none | — | optional | — |
| `ARTA_TOOLS_URL_XHIGH` | Arta relay | none | — | optional | — |
| `ARTA_TOOLS_URL_MAX` | Arta relay | none | — | optional | — |
| `ARTA_TOOLS_URL_WORKFLOW` | Arta relay | none | — | optional | — |
| `ARTA_BROKER_URL` | Arta relay | none | — | optional | `AQ_BROKER_URL` |
| `ARTA_SHELL_URL` | Arta relay | none | — | optional | `AQ_SHELL_URL` |
| `NEON_GOOGLE_U0_EMAIL` | Neon logins | none | — | optional | — |
| `NEON_GOOGLE_U0_PASSWORD` | Neon logins | standard | annual | optional | — |
| `NEON_GOOGLE_U1_EMAIL` | Neon logins | none | — | optional | — |
| `NEON_GOOGLE_U1_PASSWORD` | Neon logins | standard | annual | optional | — |
| `NEON_GOOGLE_U2_EMAIL` | Neon logins | none | — | optional | — |
| `NEON_GOOGLE_U2_PASSWORD` | Neon logins | standard | annual | optional | — |
| `NEON_GOOGLE_U3_EMAIL` | Neon logins | none | — | optional | — |
| `NEON_GOOGLE_U3_PASSWORD` | Neon logins | standard | annual | optional | — |
| `NEON_GOOGLE_U4_EMAIL` | Neon logins | none | — | optional | — |
| `NEON_GOOGLE_U4_PASSWORD` | Neon logins | standard | annual | optional | — |
| `NEON_GOOGLE_U5_EMAIL` | Neon logins | none | — | optional | — |
| `NEON_GOOGLE_U5_PASSWORD` | Neon logins | standard | annual | optional | — |
| `NEON_GITHUB_LOGINS` | Neon logins | none | — | optional | — |
| `TASK_SYNC_KEY` | Encryption | none | — | optional | `AQ_TASK_SYNC_KEY` |
| `FLAG_CASHOUT_FROZEN` | Flags | none | — | optional | `AQ_CASHOUT_FROZEN` |
| `FLAG_ALLOW_PASSWORD_LOGIN` | Flags | none | — | optional | `AQ_ALLOW_PASSWORD_LOGIN` |

## Payments

Stripe — coin purchases, donations, cash-outs.

### `STRIPE_SECRET_KEY`

- **Purpose:** Stripe live secret key (sk_live_…) — server-side calls for coin purchases, donations and cash-outs.
- **Used by:** Stripe.php, Economy.php, Extra.php · checkout + cash-out routes
- **Get / rotate:** dashboard.stripe.com → Developers → API keys → Roll secret key (or a restricted key with Checkout Sessions, PaymentIntents, Payouts/Transfers write).
- **Rotation:** annual, on the T2 tax filing date (typically 30 June); reminded outside AQ Security (critical)
- **Need:** required
- **If missing:** Paid checkout, donations and cash-outs are off (Stripe::enabled() is false).

### `STRIPE_WEBHOOK_SECRET`

- **Purpose:** Stripe webhook signing secret (whsec_…) — proves a payment event really came from Stripe.
- **Used by:** Stripe.php, Extra::stripe_webhook · POST /aq/v1/stripe/webhook
- **Get / rotate:** dashboard.stripe.com → Developers → Webhooks → the artaquest.com/wp-json/aq/v1/stripe/webhook endpoint → Roll secret.
- **Rotation:** annual, on the T2 tax filing date (typically 30 June); reminded outside AQ Security (critical)
- **Need:** required
- **If missing:** Payment events are rejected, so paid coins are not credited.

### `STRIPE_PUBLISHABLE_KEY`

- **Purpose:** Stripe publishable key (pk_live_…) — public by design, sent to browsers. Replace it when the secret key is rolled.
- **Used by:** Stripe.php, Extra.php · checkout page
- **Get / rotate:** dashboard.stripe.com → Developers → API keys.
- **Rotation:** no rotation
- **Need:** required
- **If missing:** The browser cannot open Stripe checkout.

## Email

Platform mail goes out through Azure (ACS); SMTP is the fallback. Either one is enough.

### `MAIL_ACS_CONNECTION`

- **Purpose:** Azure Communication Services connection string (endpoint=…;accesskey=…) — main sender for all platform email.
- **Used by:** Mailer.php · every outgoing email (sign-in codes, alerts, notices)
- **Get / rotate:** portal.azure.com → the Communication Services resource → Settings → Keys → Regenerate the secondary key, switch to it, then regenerate the primary.
- **Rotation:** annual, on the T2 tax filing date (typically 30 June); reminded outside AQ Security (critical)
- **Need:** this or `MAIL_SMTP_PASSWORD`
- **If missing:** Mail falls back to SMTP; with SMTP unset too, sign-in codes and alerts are not delivered.
- **Old name (still works):** `AQ_ACS_EMAIL_CONNECTION`

### `MAIL_ACS_SENDER`

- **Purpose:** Verified ACS sender address, e.g. DoNotReply@mail.artaquest.org.
- **Used by:** Mailer.php
- **Get / rotate:** portal.azure.com → Email Communication Service → the mail.artaquest.org domain → MailFrom addresses.
- **Rotation:** no rotation
- **Need:** optional
- **If missing:** The default DoNotReply@ address is used.
- **Old name (still works):** `AQ_ACS_EMAIL_SENDER`

### `MAIL_SMTP_PASSWORD`

- **Purpose:** SMTP password (app password) for the support@ mailbox — the fallback sender when ACS refuses.
- **Used by:** Mailer.php · every outgoing email when ACS is unset or fails
- **Get / rotate:** The mailbox provider (default Google: myaccount.google.com → Security → App passwords). Revoke the old app password after.
- **Rotation:** annual, on the T2 tax filing date (typically 30 June); reminded outside AQ Security (critical)
- **Need:** this or `MAIL_ACS_CONNECTION`
- **If missing:** No fallback when ACS fails.
- **Old name (still works):** `SMTP_PASS`

### `MAIL_SMTP_HOST`

- **Purpose:** SMTP host. Default smtp.gmail.com.
- **Used by:** Mailer.php
- **Get / rotate:** —
- **Rotation:** no rotation
- **Need:** optional
- **If missing:** Default is used.
- **Old name (still works):** `SMTP_HOST`

### `MAIL_SMTP_PORT`

- **Purpose:** SMTP port. Default 587 (STARTTLS); 465 = SSL.
- **Used by:** Mailer.php
- **Get / rotate:** —
- **Rotation:** no rotation
- **Need:** optional
- **If missing:** Default is used.
- **Old name (still works):** `SMTP_PORT`

### `MAIL_SMTP_USER`

- **Purpose:** SMTP username. Default support@artaquest.org.
- **Used by:** Mailer.php
- **Get / rotate:** —
- **Rotation:** no rotation
- **Need:** optional
- **If missing:** Default is used.
- **Old name (still works):** `SMTP_USER`

### `MAIL_TITAN_PASSWORD`

- **Purpose:** Titan mailbox password — handed ONLY to the ArtaMail bot, which reads and sends the Titan mailboxes.
- **Used by:** Vault::rest_titan · GET /aq/v1/secret/titan · ArtaMail
- **Get / rotate:** Titan admin panel (control.titan.email) → the mailbox → Reset password. ArtaMail picks the new one up on its next call.
- **Rotation:** annual, on the T2 tax filing date (typically 30 June); reminded outside AQ Security (critical)
- **Need:** optional
- **If missing:** ArtaMail cannot log in to Titan (the route answers 404).
- **Old name (still works):** `TITAN_PASSWORD`

### `MAIL_ALERTS_TO`

- **Purpose:** Where security and ops alerts are emailed.
- **Used by:** Mailer.php, Watchdog.php
- **Get / rotate:** —
- **Rotation:** no rotation
- **Need:** optional
- **If missing:** Alerts go to the site admin email.
- **Old name (still works):** `OPERATOR_EMAIL`

## Cloudflare

Media storage on R2 (bucket artaquest-media) and the account API token. All four storage values switch uploads to R2; with any one missing, files stay on this server.

### `CLOUDFLARE_ACCOUNT_ID`

- **Purpose:** Cloudflare account ID (32 hex) that owns the R2 bucket.
- **Used by:** Media.php · every upload and media URL
- **Get / rotate:** dash.cloudflare.com → any page → Account ID (right column).
- **Rotation:** no rotation
- **Need:** optional
- **If missing:** Uploads stay on this server.
- **Old name (still works):** `AQ_R2_ACCOUNT`

### `R2_BUCKET`

- **Purpose:** R2 bucket for media: artaquest-media.
- **Used by:** Media.php
- **Get / rotate:** dash.cloudflare.com → R2.
- **Rotation:** no rotation
- **Need:** optional
- **If missing:** Uploads stay on this server.
- **Old name (still works):** `AQ_R2_BUCKET`

### `R2_ACCESS_KEY_ID`

- **Purpose:** R2 S3 access key ID. Rotate together with R2_SECRET_ACCESS_KEY.
- **Used by:** Media.php · uploads, avatars, media library (S3 PUT/GET/HEAD/DELETE/List/Copy)
- **Get / rotate:** dash.cloudflare.com → R2 → Manage R2 API tokens → Create token: permission Object Read & Write, applied to bucket artaquest-media ONLY. Save both halves, then delete the old token.
- **Rotation:** annual, on the T2 tax filing date (typically 30 June); reminded outside AQ Security (critical)
- **Need:** optional
- **If missing:** Uploads stay on this server; existing R2 media still serves from the CDN.
- **Old name (still works):** `AQ_R2_KEY`

### `R2_SECRET_ACCESS_KEY`

- **Purpose:** R2 S3 secret access key — the secret half of R2_ACCESS_KEY_ID.
- **Used by:** Media.php
- **Get / rotate:** Shown once when the R2 API token is created (see R2_ACCESS_KEY_ID).
- **Rotation:** annual, on the T2 tax filing date (typically 30 June); reminded outside AQ Security (critical)
- **Need:** optional
- **If missing:** Uploads stay on this server.
- **Old name (still works):** `AQ_R2_SECRET`

### `MEDIA_CDN_URL`

- **Purpose:** Public base URL media is served from (the bucket public URL or its custom domain), no trailing slash.
- **Used by:** Media.php, theme template-aq-app.php
- **Get / rotate:** dash.cloudflare.com → R2 → artaquest-media → Settings → Public access.
- **Rotation:** no rotation
- **Need:** optional
- **If missing:** Media URLs point at this server.
- **Old name (still works):** `AQ_MEDIA_CDN`

### `CLOUDFLARE_API_TOKEN`

- **Purpose:** Cloudflare account API token — bucket usage on AQ Security and the bucket CORS rule.
- **Used by:** Media::usage, Media::ensure_cors
- **Get / rotate:** dash.cloudflare.com → Manage account → Account API tokens → Create: Account › Workers R2 Storage: Edit, plus Account › Account Analytics: Read; Account resources: this account only. Delete the old token after.
- **Rotation:** annual, on the T2 tax filing date (typically 30 June); reminded outside AQ Security (critical)
- **Need:** optional
- **If missing:** The storage usage card is blank. Uploads are unaffected.
- **Old name (still works):** `AQ_CF_API_TOKEN`

## Calls

Relay for room video calls when a direct connection fails. A Cloudflare TURN key OR a static TURN server; neither = direct (STUN) only.

### `CALLS_TURN_KEY_ID`

- **Purpose:** Cloudflare Realtime TURN key ID.
- **Used by:** Rooms::ice · GET /aq/v1/rooms/ice
- **Get / rotate:** dash.cloudflare.com → Realtime → TURN Server → Create key.
- **Rotation:** no rotation
- **Need:** optional
- **If missing:** Calls are direct-only; some networks cannot connect.
- **Old name (still works):** `AQ_CF_TURN_KEY_ID`

### `CALLS_TURN_KEY_TOKEN`

- **Purpose:** Cloudflare Realtime TURN key API token (pairs with CALLS_TURN_KEY_ID).
- **Used by:** Rooms::ice · GET /aq/v1/rooms/ice
- **Get / rotate:** Shown once when the TURN key is created (see CALLS_TURN_KEY_ID).
- **Rotation:** annual, on the T2 tax filing date (typically 30 June); reminded outside AQ Security (standard)
- **Need:** optional
- **If missing:** As above.
- **Old name (still works):** `AQ_CF_TURN_KEY_TOKEN`

### `CALLS_TURN_URLS`

- **Purpose:** Static TURN server URLs, comma-separated — alternative to the Cloudflare TURN key.
- **Used by:** Rooms::ice
- **Get / rotate:** Your TURN provider.
- **Rotation:** no rotation
- **Need:** optional
- **If missing:** As above.
- **Old name (still works):** `AQ_TURN_URLS`

### `CALLS_TURN_USER`

- **Purpose:** Static TURN username.
- **Used by:** Rooms::ice
- **Get / rotate:** Your TURN provider.
- **Rotation:** no rotation
- **Need:** optional
- **If missing:** As above.
- **Old name (still works):** `AQ_TURN_USER`

### `CALLS_TURN_PASSWORD`

- **Purpose:** Static TURN password.
- **Used by:** Rooms::ice
- **Get / rotate:** Your TURN provider.
- **Rotation:** annual, on the T2 tax filing date (typically 30 June); reminded outside AQ Security (standard)
- **Need:** optional
- **If missing:** As above.
- **Old name (still works):** `AQ_TURN_PASS`

### `CAST_LIVE_RELAY_URL`

- **Purpose:** ArtaCast live relay address (wss://…) — the host's browser streams the composed interview here and the relay forwards it to YouTube.
- **Used by:** CastLive.php · POST /aq/v1/artacast/live/start
- **Get / rotate:** Where tools/artacast-live-relay is deployed (see its README), behind TLS.
- **Rotation:** no rotation
- **Need:** optional
- **If missing:** Go live requires the relay. Booking still creates the YouTube broadcast.

### `CAST_LIVE_RELAY_SECRET`

- **Purpose:** Shared secret (32+ characters) sealing the one-time stream tickets the relay accepts — the same value is set on the relay.
- **Used by:** CastLive.php · POST /aq/v1/artacast/live/start
- **Get / rotate:** Generate: openssl rand -base64 48. Set it here and as CAST_LIVE_RELAY_SECRET on the relay.
- **Rotation:** annual, on the T2 tax filing date (typically 30 June); reminded outside AQ Security (standard)
- **Need:** optional
- **If missing:** As CAST_LIVE_RELAY_URL.

### `ARTACAST_RELAY_TOKEN`

- **Purpose:** Bearer token the artacast-relay VM sends to the post-production queue and the live telemetry route.
- **Used by:** CastPostQueue.php · POST /aquest/v1/cast/post/* · AQ_Cast_REST telemetry
- **Get / rotate:** Generate: openssl rand -base64 32. Set the same value as ARTACAST_RELAY_TOKEN on the relay. It is never logged.
- **Rotation:** annual, on the T2 tax filing date (typically 30 June); reminded outside AQ Security (standard)
- **Need:** optional
- **If missing:** Finished episodes stay queued and the portal does not show live pace.

### `CAST_RELAY_AZ_TENANT`

- **Purpose:** Azure tenant (directory) ID of the service principal that powers the ArtaCast relay VM on and off.
- **Used by:** CastRelay.php · cron aq_cast_relay_tick · POST /aq/v1/artacast/relay/tick
- **Get / rotate:** portal.azure.com → Microsoft Entra ID → App registrations → artacast-relay-scheduler → Directory (tenant) ID.
- **Rotation:** no rotation
- **Need:** optional
- **If missing:** The relay VM is not started before episodes or deallocated after them; it stays as an operator left it.

### `CAST_RELAY_AZ_CLIENT_ID`

- **Purpose:** Application (client) ID of the relay scheduler's service principal.
- **Used by:** CastRelay.php · cron aq_cast_relay_tick
- **Get / rotate:** App registrations → artacast-relay-scheduler → Application (client) ID.
- **Rotation:** no rotation
- **Need:** optional
- **If missing:** As CAST_RELAY_AZ_TENANT.

### `CAST_RELAY_AZ_CLIENT_SECRET`

- **Purpose:** Client secret of the relay scheduler's service principal. Its only role is the custom "ArtaCast Relay Power" (read, start, restart, deallocate) on resource group rg-artacast-relay.
- **Used by:** CastRelay.php · cron aq_cast_relay_tick
- **Get / rotate:** App registrations → artacast-relay-scheduler → Certificates & secrets → New client secret (az ad app credential reset --id <client id> --years 2). Expires; rotate before it does.
- **Rotation:** annual, on the T2 tax filing date (typically 30 June); reminded outside AQ Security (standard)
- **Need:** optional
- **If missing:** As CAST_RELAY_AZ_TENANT.

### `CAST_RELAY_AZ_SUBSCRIPTION`

- **Purpose:** Azure subscription ID that holds the relay VM.
- **Used by:** CastRelay.php · cron aq_cast_relay_tick
- **Get / rotate:** az account show --query id.
- **Rotation:** no rotation
- **Need:** optional
- **If missing:** As CAST_RELAY_AZ_TENANT.

### `CAST_RELAY_AZ_RG`

- **Purpose:** Resource group of the relay VM (default rg-artacast-relay).
- **Used by:** CastRelay.php
- **Get / rotate:** Where the VM was created.
- **Rotation:** no rotation
- **Need:** optional
- **If missing:** The default is used.

### `CAST_RELAY_AZ_VM`

- **Purpose:** Name of the relay VM (default artacast-relay).
- **Used by:** CastRelay.php
- **Get / rotate:** Where the VM was created.
- **Rotation:** no rotation
- **Need:** optional
- **If missing:** The default is used.

### `CAST_RELAY_OPS_AZ_CLIENT_ID`

- **Purpose:** Application (client) ID of the separate relay ops service principal (Azure Managed Run Command for MCP relay logs, exec, deploy, rollback).
- **Used by:** CastRelayOps.php, Mcp.php · MCP relay_logs / relay_exec / relay_deploy / relay_rollback / relay_job
- **Get / rotate:** App registrations → artacast-relay-ops → Application (client) ID.
- **Rotation:** no rotation
- **Need:** optional
- **If missing:** MCP relay ops tools return "relay ops identity not configured" and make no Azure call; power schedule is unaffected.

### `CAST_RELAY_OPS_AZ_CLIENT_SECRET`

- **Purpose:** Client secret of the separate relay ops service principal. Its only role is the custom "ArtaCast Relay Ops" (read, instanceView/read, runCommands/read+write+delete) on resource group rg-artacast-relay.
- **Used by:** CastRelayOps.php, Mcp.php · MCP relay_logs / relay_exec / relay_deploy / relay_rollback / relay_job
- **Get / rotate:** App registrations → artacast-relay-ops → Certificates & secrets → New client secret (az ad app credential reset --id <client id> --years 2). Expires; rotate before it does.
- **Rotation:** annual, on the T2 tax filing date (typically 30 June); reminded outside AQ Security (standard)
- **Need:** optional
- **If missing:** As CAST_RELAY_OPS_AZ_CLIENT_ID.

## Google

Google sign-in and YouTube.

### `GOOGLE_SIGNIN_CLIENT_ID`

- **Purpose:** Google sign-in OAuth client ID — public, embedded in the sign-in button.
- **Used by:** Auth.php, theme template-aq-app.php · sign-in page
- **Get / rotate:** console.cloud.google.com → APIs & Services → Credentials → OAuth 2.0 Client IDs (Web).
- **Rotation:** no rotation
- **Need:** required
- **If missing:** "Sign in with Google" disappears.
- **Old name (still works):** `GOOGLE_OAUTH_CLIENT_ID`

### `YOUTUBE_SERVICE_ACCOUNT_JSON`

- **Purpose:** YouTube service-account JSON key — main auth for course videos and the view monitor.
- **Used by:** YouTube.php, Offline.php · course video sync, view monitor
- **Get / rotate:** console.cloud.google.com → IAM & Admin → Service accounts → the YouTube account → Keys → Add key (JSON); then delete the old key. YouTube Data API v3 must be enabled.
- **Rotation:** annual, on the T2 tax filing date (typically 30 June); reminded outside AQ Security (standard)
- **Need:** this or `YOUTUBE_API_KEY`
- **If missing:** Falls back to YOUTUBE_API_KEY; with neither, YouTube features answer "no_key".
- **Old name (still works):** `YOUTUBE_SA_JSON`

### `YOUTUBE_LIVE_CLIENT_ID`

- **Purpose:** OAuth client ID (Web) for ArtaCast Live — the app that acts on the ArtaFather YouTube channel.
- **Used by:** CastLive.php · wp-admin → AQ Security → ArtaCast Live
- **Get / rotate:** console.cloud.google.com → APIs & Services → Credentials → OAuth 2.0 Client IDs (Web), with YouTube Data API v3 enabled; redirect URI as shown on the ArtaCast Live page.
- **Rotation:** no rotation
- **Need:** optional
- **If missing:** ArtaCast bookings create no YouTube broadcast; "Connect YouTube" is disabled.

### `YOUTUBE_LIVE_CLIENT_SECRET`

- **Purpose:** OAuth client secret for YOUTUBE_LIVE_CLIENT_ID.
- **Used by:** CastLive.php
- **Get / rotate:** Same OAuth client (see YOUTUBE_LIVE_CLIENT_ID) → Client secrets → Add secret; then delete the old one.
- **Rotation:** annual, on the T2 tax filing date (typically 30 June); reminded outside AQ Security (standard)
- **Need:** optional
- **If missing:** As YOUTUBE_LIVE_CLIENT_ID.

### `YOUTUBE_LIVE_REFRESH_TOKEN`

- **Purpose:** Refresh token for the ArtaFather channel (scope youtube) — written by "Connect YouTube", never typed by hand.
- **Used by:** CastLive.php · booking, Go live / End live
- **Get / rotate:** wp-admin → AQ Security → ArtaCast Live → Connect YouTube, signed in as the channel owner. Revoke at myaccount.google.com → Security → Third-party access.
- **Rotation:** annual, on the T2 tax filing date (typically 30 June); reminded outside AQ Security (standard)
- **Need:** optional
- **If missing:** New ArtaCast bookings get no broadcast.

### `YOUTUBE_API_KEY`

- **Purpose:** YouTube Data API key — read-only public data; alternative to the service account, and the marketplace video feed.
- **Used by:** YouTube.php, Extra.php (marketplace)
- **Get / rotate:** console.cloud.google.com → APIs & Services → Credentials → API key, restricted to YouTube Data API v3.
- **Rotation:** annual, on the T2 tax filing date (typically 30 June); reminded outside AQ Security (low)
- **Need:** this or `YOUTUBE_SERVICE_ACCOUNT_JSON`
- **If missing:** Marketplace videos are hidden; YouTube features need the service account.

### `DRIVE_ARCHIVE_SERVICE_ACCOUNT_JSON`

- **Purpose:** Google Drive service-account JSON key used to archive a user's account data before permanent deletion.
- **Used by:** DriveArchive.php, Account.php, SeedProfiles.php · account deletion and unclaimed-profile takedown
- **Get / rotate:** console.cloud.google.com → IAM & Admin → Service accounts → create/select the archive service account → Keys → Add key (JSON). Share the target Drive folder with the service account email (Editor).
- **Rotation:** annual, on the T2 tax filing date (typically 30 June); reminded outside AQ Security (standard)
- **Need:** optional
- **If missing:** Account deletion skips Drive archival when DRIVE_ARCHIVE_FAIL_MODE is open (default), or aborts with 503 when fail_closed.

### `DRIVE_ARCHIVE_FOLDER_ID`

- **Purpose:** Google Drive folder ID where account-deletion archive bundles are uploaded.
- **Used by:** DriveArchive.php · account deletion and unclaimed-profile takedown
- **Get / rotate:** drive.google.com → open the archive folder → copy the folder ID from the URL.
- **Rotation:** no rotation
- **Need:** optional
- **If missing:** As DRIVE_ARCHIVE_SERVICE_ACCOUNT_JSON.

### `DRIVE_ARCHIVE_FAIL_MODE`

- **Purpose:** Failure mode when Drive archival is unavailable during account deletion: "fail_open" (default) or "fail_closed" (abort deletion with 503).
- **Used by:** DriveArchive.php
- **Get / rotate:** Set to fail_closed in AQ Security to require archival before purge; leave unset for fail_open.
- **Rotation:** no rotation
- **Need:** optional
- **If missing:** Defaults to fail_open.

## Integrations

Publishing our work to Kaggle, GitHub gists and Zenodo.

### `KAGGLE_TOKEN`

- **Purpose:** Kaggle API token (KGAT_…) — dataset cards and reading public kernels.
- **Used by:** Kaggle.php, Extra.php, Kernel.php
- **Get / rotate:** kaggle.com/settings → API → Generate New Token; expire the old one.
- **Rotation:** annual, on the T2 tax filing date (typically 30 June); reminded outside AQ Security (low)
- **Need:** optional
- **If missing:** Kaggle cards and kernel runs are off.

### `KAGGLE_API_KEY`

- **Purpose:** Kaggle legacy API key — needed to PUSH notebooks as kernels (HTTP Basic with KAGGLE_USERNAME).
- **Used by:** Kaggle.php · notebook → kernel push
- **Get / rotate:** kaggle.com/settings → API → Create Legacy API Key (kaggle.json “key”). Expire the old one.
- **Rotation:** annual, on the T2 tax filing date (typically 30 June); reminded outside AQ Security (standard)
- **Need:** optional
- **If missing:** Notebook pushes use KAGGLE_TOKEN, which Kaggle refuses for writes.
- **Old name (still works):** `KAGGLE_KEY`

### `KAGGLE_USERNAME`

- **Purpose:** Kaggle account the API key belongs to. Default artafather.
- **Used by:** Kaggle.php
- **Get / rotate:** kaggle.json “username”.
- **Rotation:** no rotation
- **Need:** optional
- **If missing:** Default is used.

### `GITHUB_GIST_TOKEN`

- **Purpose:** GitHub token with ONLY the `gist` scope — mirrors submitted notebooks to public gists (one-click Colab).
- **Used by:** Gist.php, Kernel.php
- **Get / rotate:** github.com/settings/tokens → Generate new token (classic) → scope: gist only. Delete the old token.
- **Rotation:** annual, on the T2 tax filing date (typically 30 June); reminded outside AQ Security (low)
- **Need:** optional
- **If missing:** No gist mirror / Colab button.

### `ZENODO_TOKEN`

- **Purpose:** Zenodo personal token (deposit:write + deposit:actions) — mints DOIs for published research, notebooks and demos.
- **Used by:** Science.php, Notebook.php, Demo.php · publish flows
- **Get / rotate:** zenodo.org/account/settings/applications → Personal access tokens → New token with deposit:write and deposit:actions. Delete the old one.
- **Rotation:** annual, on the T2 tax filing date (typically 30 June); reminded outside AQ Security (low)
- **Need:** optional
- **If missing:** Published work gets no DOI.

### `INSTAGRAM_APP_ID`

- **Purpose:** Instagram OAuth app ID for "Continue with Instagram" and unclaimed-profile claiming.
- **Used by:** InstagramAuth.php · GET /aq/v1/auth/instagram/start, GET /aq/v1/auth/instagram/callback
- **Get / rotate:** developers.facebook.com → the Meta app → Instagram → API setup with Instagram login → App ID.
- **Rotation:** no rotation
- **Need:** optional
- **If missing:** Instagram OAuth redirects back with claim_error=unavailable; bio-code claiming remains available.

### `INSTAGRAM_APP_SECRET`

- **Purpose:** Instagram OAuth app secret (pairs with INSTAGRAM_APP_ID).
- **Used by:** InstagramAuth.php · GET /aq/v1/auth/instagram/callback
- **Get / rotate:** developers.facebook.com → the Meta app → Instagram → API setup with Instagram login → App secret.
- **Rotation:** annual, on the T2 tax filing date (typically 30 June); reminded outside AQ Security (standard)
- **Need:** optional
- **If missing:** As INSTAGRAM_APP_ID.

## Feeds

Optional social feeds for the marketplace page. Dormant until set.

### `X_BEARER_TOKEN`

- **Purpose:** X (Twitter) app-only bearer token — images/videos feed on the marketplace (read-only; cannot publish).
- **Used by:** Extra.php (marketplace)
- **Get / rotate:** developer.x.com → Projects & Apps → the app → Keys and tokens → Bearer token (Regenerate).
- **Rotation:** annual, on the T2 tax filing date (typically 30 June); reminded outside AQ Security (low)
- **Need:** optional
- **If missing:** That feed is hidden.

### `REDDIT_CLIENT_ID`

- **Purpose:** Reddit app client ID — educational subreddit feed.
- **Used by:** Extra.php (marketplace)
- **Get / rotate:** reddit.com/prefs/apps → a “script” app.
- **Rotation:** no rotation
- **Need:** optional
- **If missing:** That feed is hidden.

### `REDDIT_CLIENT_SECRET`

- **Purpose:** Reddit app client secret (pairs with REDDIT_CLIENT_ID).
- **Used by:** Extra.php (marketplace)
- **Get / rotate:** reddit.com/prefs/apps → the app → secret.
- **Rotation:** annual, on the T2 tax filing date (typically 30 June); reminded outside AQ Security (low)
- **Need:** optional
- **If missing:** That feed is hidden.

### `IG_ACCESS_TOKEN`

- **Purpose:** Instagram Graph API token for our own account’s media (read-only marketplace feed).
- **Used by:** Extra.php (marketplace)
- **Get / rotate:** developers.facebook.com → the app → Instagram Graph API → long-lived token.
- **Rotation:** annual, on the T2 tax filing date (typically 30 June); reminded outside AQ Security (low)
- **Need:** optional
- **If missing:** That feed is hidden.

### `IG_USER_ID`

- **Purpose:** Instagram business account ID (pairs with IG_ACCESS_TOKEN for feed and IG_PUBLISH_ACCESS_TOKEN for Reels publishing).
- **Used by:** Extra.php (marketplace), LyricVideoPublisher.php
- **Get / rotate:** Graph API Explorer → me/accounts.
- **Rotation:** no rotation
- **Need:** optional
- **If missing:** That feed is hidden and Instagram Reels publishing returns not_connected.

### `LINKEDIN_ACCESS_TOKEN`

- **Purpose:** LinkedIn token for our organisation’s posts.
- **Used by:** Extra.php (marketplace)
- **Get / rotate:** linkedin.com/developers → the app → Auth → token.
- **Rotation:** annual, on the T2 tax filing date (typically 30 June); reminded outside AQ Security (low)
- **Need:** optional
- **If missing:** That feed is hidden.

## Social publishing

Admin-only and auto-publish credentials for official ArtaQuest pages/channels only (never @artafather YOUTUBE_LIVE_* or personal accounts; IG_USER_ID is shared from Feeds).

### `YOUTUBE_ARTAQUEST_CLIENT_ID`

- **Purpose:** OAuth client ID (Web) for the official ArtaQuest YouTube channel (separate from ArtaCast Live YOUTUBE_LIVE_CLIENT_ID on @artafather).
- **Used by:** LyricVideoPublisher.php · POST /aq/v1/studio/lyric-video/publish · auto-publish
- **Get / rotate:** console.cloud.google.com → APIs & Services → Credentials → OAuth 2.0 Client IDs (Web), with YouTube Data API v3 enabled.
- **Rotation:** no rotation
- **Need:** optional
- **If missing:** YouTube and YouTube Shorts auto-publishing returns not_connected (never falls back to YOUTUBE_LIVE_*).

### `YOUTUBE_ARTAQUEST_CLIENT_SECRET`

- **Purpose:** OAuth client secret for YOUTUBE_ARTAQUEST_CLIENT_ID (official ArtaQuest YouTube channel).
- **Used by:** LyricVideoPublisher.php · POST /aq/v1/studio/lyric-video/publish · auto-publish
- **Get / rotate:** Same OAuth client (see YOUTUBE_ARTAQUEST_CLIENT_ID) → Client secrets → Add secret; then delete the old one.
- **Rotation:** annual, on the T2 tax filing date (typically 30 June); reminded outside AQ Security (standard)
- **Need:** optional
- **If missing:** As YOUTUBE_ARTAQUEST_CLIENT_ID.

### `YOUTUBE_ARTAQUEST_REFRESH_TOKEN`

- **Purpose:** OAuth refresh token (scope youtube.upload) for the official ArtaQuest YouTube channel only (never @artafather).
- **Used by:** LyricVideoPublisher.php · POST /aq/v1/studio/lyric-video/publish · auto-publish
- **Get / rotate:** Authorize YOUTUBE_ARTAQUEST_CLIENT_ID signed in as the official ArtaQuest channel owner with offline access; revoke at myaccount.google.com → Security → Third-party access.
- **Rotation:** annual, on the T2 tax filing date (typically 30 June); reminded outside AQ Security (standard)
- **Need:** optional
- **If missing:** YouTube and YouTube Shorts auto-publishing returns not_connected (never falls back to YOUTUBE_LIVE_*).

### `IG_PUBLISH_ACCESS_TOKEN`

- **Purpose:** Instagram Graph API long-lived token with instagram_content_publish permission (pairs with IG_USER_ID). Separate from read-only IG_ACCESS_TOKEN.
- **Used by:** LyricVideoPublisher.php · POST /aq/v1/studio/lyric-video/publish
- **Get / rotate:** developers.facebook.com → the Meta app → Instagram Graph API → long-lived token with instagram_content_publish and pages_read_engagement scopes.
- **Rotation:** annual, on the T2 tax filing date (typically 30 June); reminded outside AQ Security (standard)
- **Need:** optional
- **If missing:** One-click Instagram Reels publishing returns not_connected.

### `FB_PAGE_ID`

- **Purpose:** Official ArtaQuest Facebook Page ID (pairs with FB_PAGE_ACCESS_TOKEN).
- **Used by:** LyricVideoPublisher.php · POST /aq/v1/studio/lyric-video/publish
- **Get / rotate:** facebook.com → Page → About → Page transparency (or Graph API Explorer → me/accounts).
- **Rotation:** no rotation
- **Need:** optional
- **If missing:** One-click Facebook video publishing returns not_connected.

### `FB_PAGE_ACCESS_TOKEN`

- **Purpose:** Facebook Page access token with pages_manage_posts and publish_video permissions (pairs with FB_PAGE_ID).
- **Used by:** LyricVideoPublisher.php · POST /aq/v1/studio/lyric-video/publish
- **Get / rotate:** developers.facebook.com → Graph API Explorer → select the official Page → generate long-lived Page token with pages_manage_posts and publish_video.
- **Rotation:** annual, on the T2 tax filing date (typically 30 June); reminded outside AQ Security (standard)
- **Need:** optional
- **If missing:** One-click Facebook video publishing returns not_connected.

### `X_PUBLISH_ACCESS_TOKEN`

- **Purpose:** X (Twitter) OAuth 2.0 user-context access token with tweet.write, tweet.read, users.read, and media.write scopes. App-only X_BEARER_TOKEN cannot publish.
- **Used by:** LyricVideoPublisher.php · POST /aq/v1/studio/lyric-video/publish
- **Get / rotate:** developer.x.com → Projects & Apps → User authentication settings (OAuth 2.0 with Read and Write + media.write) → authorize the official account.
- **Rotation:** annual, on the T2 tax filing date (typically 30 June); reminded outside AQ Security (standard)
- **Need:** optional
- **If missing:** Falls back to X_PUBLISH_REFRESH_TOKEN + X_PUBLISH_CLIENT_ID; with neither set, X publishing returns not_connected.

### `X_PUBLISH_CLIENT_ID`

- **Purpose:** X (Twitter) OAuth 2.0 client ID for refreshing the official ArtaQuest X publishing token (pairs with X_PUBLISH_REFRESH_TOKEN).
- **Used by:** LyricVideoPublisher.php · POST /aq/v1/studio/lyric-video/publish · auto-publish
- **Get / rotate:** developer.x.com → Projects & Apps → the app → Keys and tokens → OAuth 2.0 Client ID.
- **Rotation:** no rotation
- **Need:** optional
- **If missing:** X OAuth refresh is off; falls back to short-lived X_PUBLISH_ACCESS_TOKEN if set.

### `X_PUBLISH_CLIENT_SECRET`

- **Purpose:** Optional X (Twitter) OAuth 2.0 client secret for confidential apps (sent via HTTP Basic auth during refresh; leave unset for public PKCE apps).
- **Used by:** LyricVideoPublisher.php · POST /aq/v1/studio/lyric-video/publish · auto-publish
- **Get / rotate:** developer.x.com → Projects & Apps → the app → Keys and tokens → OAuth 2.0 Client Secret.
- **Rotation:** annual, on the T2 tax filing date (typically 30 June); reminded outside AQ Security (standard)
- **Need:** optional
- **If missing:** X token refresh sends client_id without Basic auth (public client mode).

### `X_PUBLISH_REFRESH_TOKEN`

- **Purpose:** X (Twitter) OAuth 2.0 refresh token with offline.access, tweet.write, tweet.read, users.read, and media.write scopes. Rotated tokens are persisted back to AQ Security automatically.
- **Used by:** LyricVideoPublisher.php · POST /aq/v1/studio/lyric-video/publish · auto-publish
- **Get / rotate:** Authorize X_PUBLISH_CLIENT_ID as the official ArtaQuest X account with offline.access scope.
- **Rotation:** annual, on the T2 tax filing date (typically 30 June); reminded outside AQ Security (standard)
- **Need:** optional
- **If missing:** X publishing cannot refresh expired access tokens; falls back to X_PUBLISH_ACCESS_TOKEN if set, else returns not_connected.

### `BLUESKY_HANDLE`

- **Purpose:** Official ArtaQuest Bluesky handle or DID (e.g. artaquest.bsky.social; pairs with BLUESKY_APP_PASSWORD).
- **Used by:** LyricVideoPublisher.php · POST /aq/v1/studio/lyric-video/publish
- **Get / rotate:** bsky.app → Settings → Account handle.
- **Rotation:** no rotation
- **Need:** optional
- **If missing:** One-click Bluesky video publishing returns not_connected.

### `BLUESKY_APP_PASSWORD`

- **Purpose:** Bluesky App Password for official video posts (never the main account password; pairs with BLUESKY_HANDLE).
- **Used by:** LyricVideoPublisher.php · POST /aq/v1/studio/lyric-video/publish
- **Get / rotate:** bsky.app → Settings → Privacy and security → App passwords → Add App Password. Revoke the old one after.
- **Rotation:** annual, on the T2 tax filing date (typically 30 June); reminded outside AQ Security (standard)
- **Need:** optional
- **If missing:** One-click Bluesky video publishing returns not_connected.

### `TIKTOK_ACCESS_TOKEN`

- **Purpose:** TikTok Content Posting API v2 OAuth 2.0 access token (video.publish scope, 24h TTL) for the official ArtaQuest TikTok account. Refreshed automatically when TIKTOK_REFRESH_TOKEN + TIKTOK_CLIENT_KEY + TIKTOK_CLIENT_SECRET are set.
- **Used by:** LyricVideoPublisher.php · POST /aq/v1/studio/lyric-video/publish · auto-publish
- **Get / rotate:** developers.tiktok.com → the app → Content Posting API → authorize the official ArtaQuest account with video.publish scope.
- **Rotation:** annual, on the T2 tax filing date (typically 30 June); reminded outside AQ Security (standard)
- **Need:** optional
- **If missing:** Falls back to refreshing via TIKTOK_REFRESH_TOKEN + TIKTOK_CLIENT_KEY + TIKTOK_CLIENT_SECRET; with neither set, TikTok publishing returns not_connected.

### `TIKTOK_CLIENT_KEY`

- **Purpose:** TikTok OAuth v2 client key for refreshing the official ArtaQuest TikTok publishing token (pairs with TIKTOK_CLIENT_SECRET and TIKTOK_REFRESH_TOKEN).
- **Used by:** LyricVideoPublisher.php · POST /aq/v1/studio/lyric-video/publish · auto-publish
- **Get / rotate:** developers.tiktok.com → Manage apps → the official ArtaQuest app → Client key.
- **Rotation:** no rotation
- **Need:** optional
- **If missing:** TikTok OAuth refresh is off; falls back to short-lived TIKTOK_ACCESS_TOKEN if set.

### `TIKTOK_CLIENT_SECRET`

- **Purpose:** TikTok OAuth v2 client secret for refreshing the official ArtaQuest TikTok publishing token (pairs with TIKTOK_CLIENT_KEY and TIKTOK_REFRESH_TOKEN).
- **Used by:** LyricVideoPublisher.php · POST /aq/v1/studio/lyric-video/publish · auto-publish
- **Get / rotate:** developers.tiktok.com → Manage apps → the official ArtaQuest app → Client secret.
- **Rotation:** annual, on the T2 tax filing date (typically 30 June); reminded outside AQ Security (standard)
- **Need:** optional
- **If missing:** TikTok OAuth refresh is off; falls back to short-lived TIKTOK_ACCESS_TOKEN if set.

### `TIKTOK_REFRESH_TOKEN`

- **Purpose:** TikTok OAuth v2 refresh token (365-day TTL, video.publish scope) for refreshing expired 24h access tokens automatically. Updated access and rotated refresh tokens are persisted back to AQ Security.
- **Used by:** LyricVideoPublisher.php · POST /aq/v1/studio/lyric-video/publish · auto-publish
- **Get / rotate:** Authorize TIKTOK_CLIENT_KEY as the official ArtaQuest TikTok account with video.publish scope.
- **Rotation:** annual, on the T2 tax filing date (typically 30 June); reminded outside AQ Security (standard)
- **Need:** optional
- **If missing:** TikTok publishing cannot refresh expired access tokens; falls back to TIKTOK_ACCESS_TOKEN if set, else returns not_connected.

### `SOUNDCLOUD_ACCESS_TOKEN`

- **Purpose:** SoundCloud OAuth 2.1 access token (~1h TTL) for uploading audio tracks to the official ArtaQuest SoundCloud account. Refreshed automatically when SOUNDCLOUD_CLIENT_ID + SOUNDCLOUD_CLIENT_SECRET + SOUNDCLOUD_REFRESH_TOKEN are set.
- **Used by:** LyricVideoPublisher.php · POST /aq/v1/studio/lyric-video/publish · auto-publish
- **Get / rotate:** soundcloud.com/you/apps → authorize the official ArtaQuest SoundCloud account and store the OAuth access token here.
- **Rotation:** annual, on the T2 tax filing date (typically 30 June); reminded outside AQ Security (standard)
- **Need:** optional
- **If missing:** Falls back to refreshing via SOUNDCLOUD_CLIENT_ID + SOUNDCLOUD_CLIENT_SECRET + SOUNDCLOUD_REFRESH_TOKEN; with neither set, SoundCloud audio publishing returns not_connected.

### `SOUNDCLOUD_CLIENT_ID`

- **Purpose:** SoundCloud OAuth 2.1 client ID for refreshing the official ArtaQuest SoundCloud publishing token (pairs with SOUNDCLOUD_CLIENT_SECRET and SOUNDCLOUD_REFRESH_TOKEN).
- **Used by:** LyricVideoPublisher.php · POST /aq/v1/studio/lyric-video/publish · auto-publish
- **Get / rotate:** soundcloud.com/you/apps → ArtaQuest app → Client ID.
- **Rotation:** no rotation
- **Need:** optional
- **If missing:** SoundCloud OAuth auto-refresh is off; falls back to short-lived SOUNDCLOUD_ACCESS_TOKEN if set.

### `SOUNDCLOUD_CLIENT_SECRET`

- **Purpose:** SoundCloud OAuth 2.1 client secret for refreshing the official ArtaQuest SoundCloud publishing token (pairs with SOUNDCLOUD_CLIENT_ID and SOUNDCLOUD_REFRESH_TOKEN).
- **Used by:** LyricVideoPublisher.php · POST /aq/v1/studio/lyric-video/publish · auto-publish
- **Get / rotate:** soundcloud.com/you/apps → ArtaQuest app → Client Secret.
- **Rotation:** annual, on the T2 tax filing date (typically 30 June); reminded outside AQ Security (standard)
- **Need:** optional
- **If missing:** SoundCloud OAuth auto-refresh is off; falls back to short-lived SOUNDCLOUD_ACCESS_TOKEN if set.

### `SOUNDCLOUD_REFRESH_TOKEN`

- **Purpose:** SoundCloud OAuth 2.1 single-use refresh token for automatically refreshing expired ~1h access tokens. Rotated access and refresh tokens are persisted back to AQ Security under a lock.
- **Used by:** LyricVideoPublisher.php · POST /aq/v1/studio/lyric-video/publish · auto-publish
- **Get / rotate:** Authorize SOUNDCLOUD_CLIENT_ID as the official ArtaQuest SoundCloud account and store the initial refresh_token here.
- **Rotation:** annual, on the T2 tax filing date (typically 30 June); reminded outside AQ Security (standard)
- **Need:** optional
- **If missing:** SoundCloud publishing cannot refresh expired access tokens; falls back to SOUNDCLOUD_ACCESS_TOKEN if set, else returns not_connected.

### `LINKEDIN_ORG_URN`

- **Purpose:** Official ArtaQuest LinkedIn organization URN (must match urn:li:organization:<id>; personal urn:li:person:* profiles are rejected).
- **Used by:** LyricVideoPublisher.php · auto-publish
- **Get / rotate:** linkedin.com → ArtaQuest Company Page Admin URL (numeric organization ID) formatted as urn:li:organization:<id>.
- **Rotation:** no rotation
- **Need:** optional
- **If missing:** LinkedIn organization publishing returns not_connected.

### `LINKEDIN_PUBLISH_ACCESS_TOKEN`

- **Purpose:** LinkedIn OAuth 2.0 access token with w_organization_social scope (pairs with LINKEDIN_ORG_URN). Separate from read-only LINKEDIN_ACCESS_TOKEN.
- **Used by:** LyricVideoPublisher.php · auto-publish
- **Get / rotate:** linkedin.com/developers → the app → Auth → OAuth 2.0 token with w_organization_social for an ArtaQuest Company Page admin.
- **Rotation:** annual, on the T2 tax filing date (typically 30 June); reminded outside AQ Security (standard)
- **Need:** optional
- **If missing:** LinkedIn organization publishing returns not_connected.

## Bot tokens

Tokens WE mint (openssl rand -hex 32). Each unlocks one set of routes for one outside bot; the same value is set on the bot's host.

### `BOT_ARTA_TOKEN`

- **Purpose:** Token the Arta brain sends (X-Arta-Token) to claim @arta mentions and post replies. ≥32 chars; same value as ARTA_REPLY_TOKEN on the brain.
- **Used by:** Arta.php · POST /aq/v1/arta/* · Arta brain (arta-brain/)
- **Get / rotate:** Mint: openssl rand -hex 32. Set it here AND in the brain’s env, then restart the brain.
- **Rotation:** annual, on the T2 tax filing date (typically 30 June); reminded outside AQ Security (standard)
- **Need:** optional
- **If missing:** Mentions queue but nobody answers them.
- **Old name (still works):** `AQ_ARTA_REPLY_TOKEN`

### `BOT_ARTAMAIL_TOKEN`

- **Purpose:** Token ArtaMail sends to its ONE route, GET /aq/v1/secret/titan. ≥32 chars; not the Titan password.
- **Used by:** Vault::rest_titan · GET /aq/v1/secret/titan · ArtaMail
- **Get / rotate:** Mint: openssl rand -hex 32. Set it here AND in ArtaMail’s config.
- **Rotation:** annual, on the T2 tax filing date (typically 30 June); reminded outside AQ Security (standard)
- **Need:** optional
- **If missing:** ArtaMail gets 401 and cannot read or send Titan mail.
- **Old name (still works):** `AQ_ARTAMAIL_TOKEN`

### `MCP_NEON_TOKEN_HASHES`

- **Purpose:** SHA-256 hashes of the six Neon tokens for the ArtaSite MCP server, as "A:<hex>,B:<hex>,C:<hex>,D:<hex>,E:<hex>,F:<hex>". Hashes only: the plaintext tokens stay on the manager's machine. Unset = the MCP server refuses everyone.
- **Used by:** Mcp.php · POST /aq/v1/mcp · the Neons' Gemini MCP connections
- **Get / rotate:** Mint on the bot box: tools/mcp-tokens.sh (or --only <LETTER> to add one Neon without touching existing tokens; writes to /home/box/.secrets/artasite-mcp.env, mode 600, and prints only this hashes line). Paste the line here. Re-run with --rotate to rotate all six; every Neon then reconnects with its new URL.
- **Rotation:** annual, on the T2 tax filing date (typically 30 June); reminded outside AQ Security (standard)
- **Need:** optional
- **If missing:** Every MCP call answers 401.

### `GITHUB_MCP_TOKEN`

- **Purpose:** GitHub token the MCP server acts with on ArtaQuest/artasite: read code, create branches, commit, open/update/merge pull requests, read/write issues, read and re-run CI. One bot (the MCP server), one repository — but merging main deploys production, so scope it to ArtaQuest/artasite only.
- **Used by:** Mcp.php · POST /aq/v1/mcp (gh_* and task_* tools)
- **Get / rotate:** github.com/settings/personal-access-tokens → Fine-grained token → Resource owner ArtaQuest → Only ArtaQuest/artasite → Contents: read and write, Issues: read and write, Pull requests: read and write, Actions: read and write, Checks: read, Metadata: read. Set an expiry and rotate with the T2 reminder.
- **Rotation:** annual, on the T2 tax filing date (typically 30 June); reminded outside AQ Security (standard)
- **Need:** optional
- **If missing:** The gh_* MCP tools answer "GITHUB_MCP_TOKEN is not set".

### `BOT_ARTASEARCH_TOKEN`

- **Purpose:** Token the ArtaSearch scan box sends (X-AQ-Alumni-Token) to POST /aq/v1/outreach/alumni/ingest. ≥32 chars.
- **Used by:** AlumniSearch.php · POST /aq/v1/outreach/alumni/ingest · ArtaSearch scan box
- **Get / rotate:** Mint: openssl rand -hex 32. Set it here AND on the scan box.
- **Rotation:** annual, on the T2 tax filing date (typically 30 June); reminded outside AQ Security (standard)
- **Need:** optional
- **If missing:** Alumni ingest is refused.
- **Old name (still works):** `AQ_ALUMNI_INGEST_TOKEN`

### `BOT_WORKER_TOKEN`

- **Purpose:** Token the relay daemons send (X-AQ-Worker) to every `worker` route: relay/poll|complete|stream, translate, compete, chant, science review, shell roster. Unset = all of them closed.
- **Used by:** Rest::worker_ok, Relay.php · POST /aq/v1/relay/* · Arta relay VM, translation/review/compete daemons, ArtaShell VM
- **Get / rotate:** Mint: openssl rand -hex 32. Set it here AND on every relay daemon (same value).
- **Rotation:** annual, on the T2 tax filing date (typically 30 June); reminded outside AQ Security (standard)
- **Need:** optional
- **If missing:** Every relay daemon gets 401: Arta turns, translations, competition and science reviews, and ArtaShell rosters stop.
- **Old name (still works):** `AQ_WORKER_TOKEN`

## Arta relay

Where Arta turns and ArtaShell sessions are sent (endpoints, not credentials) and the secret that signs them.

### `ARTA_RELAY_SECRET`

- **Purpose:** Shared HMAC secret that signs relay and ArtaShell job tokens.
- **Used by:** Relay.php, Shell.php
- **Get / rotate:** Mint: openssl rand -hex 32. Set it here AND on the relay/shell VM.
- **Rotation:** annual, on the T2 tax filing date (typically 30 June); reminded outside AQ Security (standard)
- **Need:** optional
- **If missing:** Relay and shell jobs cannot be verified.
- **Old name (still works):** `AQ_TURN_SECRET`

### `ARTA_RELAY_URL`

- **Purpose:** Default Arta turn endpoint. A tier can override it with ARTA_RELAY_URL_<TIER>.
- **Used by:** Relay.php
- **Get / rotate:** Your relay VM.
- **Rotation:** no rotation
- **Need:** optional
- **If missing:** Turns wait for a polling daemon.
- **Old name (still works):** `AQ_TURN_URL`

### `ARTA_TOOLS_URL`

- **Purpose:** Default Arta TOOLS endpoint when a tier has none of its own.
- **Used by:** Relay.php
- **Get / rotate:** Your relay VM.
- **Rotation:** no rotation
- **Need:** optional
- **If missing:** Tool turns use the plain relay.
- **Old name (still works):** `AQ_TURN_URL_TOOLS`

### `ARTA_TOOLS_URL_LOW`

- **Purpose:** Arta tools endpoint — Low tier.
- **Used by:** Relay.php
- **Get / rotate:** Your relay VM.
- **Rotation:** no rotation
- **Need:** optional
- **If missing:** ARTA_TOOLS_URL is used.

### `ARTA_TOOLS_URL_MEDIUM`

- **Purpose:** Arta tools endpoint — Medium tier.
- **Used by:** Relay.php
- **Get / rotate:** Your relay VM.
- **Rotation:** no rotation
- **Need:** optional
- **If missing:** ARTA_TOOLS_URL is used.

### `ARTA_TOOLS_URL_HIGH`

- **Purpose:** Arta tools endpoint — High tier.
- **Used by:** Relay.php
- **Get / rotate:** Your relay VM.
- **Rotation:** no rotation
- **Need:** optional
- **If missing:** ARTA_TOOLS_URL is used.

### `ARTA_TOOLS_URL_XHIGH`

- **Purpose:** Arta tools endpoint — X-High tier.
- **Used by:** Relay.php
- **Get / rotate:** Your relay VM.
- **Rotation:** no rotation
- **Need:** optional
- **If missing:** ARTA_TOOLS_URL is used.

### `ARTA_TOOLS_URL_MAX`

- **Purpose:** Arta tools endpoint — Max tier.
- **Used by:** Relay.php
- **Get / rotate:** Your relay VM.
- **Rotation:** no rotation
- **Need:** optional
- **If missing:** ARTA_TOOLS_URL is used.

### `ARTA_TOOLS_URL_WORKFLOW`

- **Purpose:** Arta tools endpoint — multi-agent Workflow turns.
- **Used by:** Relay.php
- **Get / rotate:** Your relay VM.
- **Rotation:** no rotation
- **Need:** optional
- **If missing:** ARTA_TOOLS_URL is used.

### `ARTA_BROKER_URL`

- **Purpose:** Broker endpoint passed to the relay with each tools turn.
- **Used by:** Relay.php
- **Get / rotate:** Your relay VM.
- **Rotation:** no rotation
- **Need:** optional
- **If missing:** No broker is passed.
- **Old name (still works):** `AQ_BROKER_URL`

### `ARTA_SHELL_URL`

- **Purpose:** ArtaShell endpoint (the member terminal).
- **Used by:** Shell.php · /aq/v1/shell/*
- **Get / rotate:** Your shell VM.
- **Rotation:** no rotation
- **Need:** optional
- **If missing:** ArtaShell is off.
- **Old name (still works):** `AQ_SHELL_URL`

## Neon logins

The six Google accounts the Neon (Gemini) team signs in with — docs/HANDOFF-ARTACAST.md §7.1. Stored here as the master copy; a GitHub-authenticated bot machine reads them through ONE route, tools/neon-creds.sh.

### `NEON_GOOGLE_U0_EMAIL`

- **Purpose:** Google account email in Neon slot U0 (matched to its Neon letter by the address, not the number; the six addresses are listed in docs/HANDOFF-ARTACAST.md §7.1).
- **Used by:** Vault::rest_neon · GET /aq/v1/secret/neon · tools/neon-creds.sh
- **Get / rotate:** Set it here (AQ Security → Neon logins). Slots U0–U5 may hold the accounts in any order.
- **Rotation:** no rotation
- **Need:** optional
- **If missing:** That Neon login is missing from the route reply.

### `NEON_GOOGLE_U0_PASSWORD`

- **Purpose:** Google password for the account in NEON_GOOGLE_U0_EMAIL. Never printed, logged or committed.
- **Used by:** Vault::rest_neon · GET /aq/v1/secret/neon · tools/neon-creds.sh
- **Get / rotate:** accounts.google.com → Security → Password; then rotate it here. Neon C also needs a 2-Step phone approval.
- **Rotation:** annual, on the T2 tax filing date (typically 30 June); reminded outside AQ Security (standard)
- **Need:** optional
- **If missing:** That Neon cannot be signed in on a fresh bot machine without asking the owner.

### `NEON_GOOGLE_U1_EMAIL`

- **Purpose:** Google account email in Neon slot U1 (matched to its Neon letter by the address, not the number; the six addresses are listed in docs/HANDOFF-ARTACAST.md §7.1).
- **Used by:** Vault::rest_neon · GET /aq/v1/secret/neon · tools/neon-creds.sh
- **Get / rotate:** Set it here (AQ Security → Neon logins). Slots U0–U5 may hold the accounts in any order.
- **Rotation:** no rotation
- **Need:** optional
- **If missing:** That Neon login is missing from the route reply.

### `NEON_GOOGLE_U1_PASSWORD`

- **Purpose:** Google password for the account in NEON_GOOGLE_U1_EMAIL. Never printed, logged or committed.
- **Used by:** Vault::rest_neon · GET /aq/v1/secret/neon · tools/neon-creds.sh
- **Get / rotate:** accounts.google.com → Security → Password; then rotate it here. Neon C also needs a 2-Step phone approval.
- **Rotation:** annual, on the T2 tax filing date (typically 30 June); reminded outside AQ Security (standard)
- **Need:** optional
- **If missing:** That Neon cannot be signed in on a fresh bot machine without asking the owner.

### `NEON_GOOGLE_U2_EMAIL`

- **Purpose:** Google account email in Neon slot U2 (matched to its Neon letter by the address, not the number; the six addresses are listed in docs/HANDOFF-ARTACAST.md §7.1).
- **Used by:** Vault::rest_neon · GET /aq/v1/secret/neon · tools/neon-creds.sh
- **Get / rotate:** Set it here (AQ Security → Neon logins). Slots U0–U5 may hold the accounts in any order.
- **Rotation:** no rotation
- **Need:** optional
- **If missing:** That Neon login is missing from the route reply.

### `NEON_GOOGLE_U2_PASSWORD`

- **Purpose:** Google password for the account in NEON_GOOGLE_U2_EMAIL. Never printed, logged or committed.
- **Used by:** Vault::rest_neon · GET /aq/v1/secret/neon · tools/neon-creds.sh
- **Get / rotate:** accounts.google.com → Security → Password; then rotate it here. Neon C also needs a 2-Step phone approval.
- **Rotation:** annual, on the T2 tax filing date (typically 30 June); reminded outside AQ Security (standard)
- **Need:** optional
- **If missing:** That Neon cannot be signed in on a fresh bot machine without asking the owner.

### `NEON_GOOGLE_U3_EMAIL`

- **Purpose:** Google account email in Neon slot U3 (matched to its Neon letter by the address, not the number; the six addresses are listed in docs/HANDOFF-ARTACAST.md §7.1).
- **Used by:** Vault::rest_neon · GET /aq/v1/secret/neon · tools/neon-creds.sh
- **Get / rotate:** Set it here (AQ Security → Neon logins). Slots U0–U5 may hold the accounts in any order.
- **Rotation:** no rotation
- **Need:** optional
- **If missing:** That Neon login is missing from the route reply.

### `NEON_GOOGLE_U3_PASSWORD`

- **Purpose:** Google password for the account in NEON_GOOGLE_U3_EMAIL. Never printed, logged or committed.
- **Used by:** Vault::rest_neon · GET /aq/v1/secret/neon · tools/neon-creds.sh
- **Get / rotate:** accounts.google.com → Security → Password; then rotate it here. Neon C also needs a 2-Step phone approval.
- **Rotation:** annual, on the T2 tax filing date (typically 30 June); reminded outside AQ Security (standard)
- **Need:** optional
- **If missing:** That Neon cannot be signed in on a fresh bot machine without asking the owner.

### `NEON_GOOGLE_U4_EMAIL`

- **Purpose:** Google account email in Neon slot U4 (matched to its Neon letter by the address, not the number; the six addresses are listed in docs/HANDOFF-ARTACAST.md §7.1).
- **Used by:** Vault::rest_neon · GET /aq/v1/secret/neon · tools/neon-creds.sh
- **Get / rotate:** Set it here (AQ Security → Neon logins). Slots U0–U5 may hold the accounts in any order.
- **Rotation:** no rotation
- **Need:** optional
- **If missing:** That Neon login is missing from the route reply.

### `NEON_GOOGLE_U4_PASSWORD`

- **Purpose:** Google password for the account in NEON_GOOGLE_U4_EMAIL. Never printed, logged or committed.
- **Used by:** Vault::rest_neon · GET /aq/v1/secret/neon · tools/neon-creds.sh
- **Get / rotate:** accounts.google.com → Security → Password; then rotate it here. Neon C also needs a 2-Step phone approval.
- **Rotation:** annual, on the T2 tax filing date (typically 30 June); reminded outside AQ Security (standard)
- **Need:** optional
- **If missing:** That Neon cannot be signed in on a fresh bot machine without asking the owner.

### `NEON_GOOGLE_U5_EMAIL`

- **Purpose:** Google account email in Neon slot U5 (matched to its Neon letter by the address, not the number; the six addresses are listed in docs/HANDOFF-ARTACAST.md §7.1).
- **Used by:** Vault::rest_neon · GET /aq/v1/secret/neon · tools/neon-creds.sh
- **Get / rotate:** Set it here (AQ Security → Neon logins). Slots U0–U5 may hold the accounts in any order.
- **Rotation:** no rotation
- **Need:** optional
- **If missing:** That Neon login is missing from the route reply.

### `NEON_GOOGLE_U5_PASSWORD`

- **Purpose:** Google password for the account in NEON_GOOGLE_U5_EMAIL. Never printed, logged or committed.
- **Used by:** Vault::rest_neon · GET /aq/v1/secret/neon · tools/neon-creds.sh
- **Get / rotate:** accounts.google.com → Security → Password; then rotate it here. Neon C also needs a 2-Step phone approval.
- **Rotation:** annual, on the T2 tax filing date (typically 30 June); reminded outside AQ Security (standard)
- **Need:** optional
- **If missing:** That Neon cannot be signed in on a fresh bot machine without asking the owner.

### `NEON_GITHUB_LOGINS`

- **Purpose:** GitHub logins allowed to read the Neon logins, comma-separated. Unset = artafather and ArtaCEO. The caller also needs write access to ArtaQuest/artasite.
- **Used by:** Vault::rest_neon · GET /aq/v1/secret/neon · tools/neon-creds.sh
- **Get / rotate:** Type the logins here; no secret.
- **Rotation:** no rotation
- **Need:** optional
- **If missing:** Only artafather and ArtaCEO can read the route.

## Encryption

Keys for data we encrypt ourselves.

### `TASK_SYNC_KEY`

- **Purpose:** Optional dedicated key for ArtaTask phone-sync blobs. Do NOT rotate on a clock: changing it strands rows until phones re-upload (docs/artatask-sync.md).
- **Used by:** TaskSync.php · /aq/v1/task-sync/* · ArtaTask app
- **Get / rotate:** Mint: openssl rand -base64 32.
- **Rotation:** no rotation
- **Need:** optional
- **If missing:** Blobs are encrypted with a key derived from wp-config AUTH_KEY/AUTH_SALT instead.
- **Old name (still works):** `AQ_TASK_SYNC_KEY`

## Flags

Switches: set = on. Not credentials.

### `FLAG_CASHOUT_FROZEN`

- **Purpose:** Set (any value) to freeze coin cash-outs during an incident.
- **Used by:** Economy.php, Extra.php, Integrity.php
- **Get / rotate:** —
- **Rotation:** no rotation
- **Need:** optional
- **If missing:** Cash-outs are open (normal).
- **Old name (still works):** `AQ_CASHOUT_FROZEN`

### `FLAG_ALLOW_PASSWORD_LOGIN`

- **Purpose:** RECOVERY ONLY — re-enables password logins. Must stay UNSET (password hashes are public).
- **Used by:** Auth.php, Health.php, Watchdog.php
- **Get / rotate:** —
- **Rotation:** no rotation
- **Need:** optional
- **If missing:** Password logins are off (normal).
- **Old name (still works):** `AQ_ALLOW_PASSWORD_LOGIN`

## Renamed on 2026-10-26

Old names keep resolving from the vault, the environment and `wp-config.php`. The first admin page load (or the next Watchdog run) moves vault entries to the new name — the ciphertext is copied unchanged and each move is written to the audit log by name only. A constant or env var with an old name keeps working; rename it at leisure.

| Old name | New name |
|---|---|
| `AQ_ACS_EMAIL_CONNECTION` | `MAIL_ACS_CONNECTION` |
| `AQ_ACS_EMAIL_SENDER` | `MAIL_ACS_SENDER` |
| `SMTP_PASS` | `MAIL_SMTP_PASSWORD` |
| `SMTP_HOST` | `MAIL_SMTP_HOST` |
| `SMTP_PORT` | `MAIL_SMTP_PORT` |
| `SMTP_USER` | `MAIL_SMTP_USER` |
| `TITAN_PASSWORD` | `MAIL_TITAN_PASSWORD` |
| `OPERATOR_EMAIL` | `MAIL_ALERTS_TO` |
| `AQ_R2_ACCOUNT` | `CLOUDFLARE_ACCOUNT_ID` |
| `AQ_R2_BUCKET` | `R2_BUCKET` |
| `AQ_R2_KEY` | `R2_ACCESS_KEY_ID` |
| `AQ_R2_SECRET` | `R2_SECRET_ACCESS_KEY` |
| `AQ_MEDIA_CDN` | `MEDIA_CDN_URL` |
| `AQ_CF_API_TOKEN` | `CLOUDFLARE_API_TOKEN` |
| `AQ_CF_TURN_KEY_ID` | `CALLS_TURN_KEY_ID` |
| `AQ_CF_TURN_KEY_TOKEN` | `CALLS_TURN_KEY_TOKEN` |
| `AQ_TURN_URLS` | `CALLS_TURN_URLS` |
| `AQ_TURN_USER` | `CALLS_TURN_USER` |
| `AQ_TURN_PASS` | `CALLS_TURN_PASSWORD` |
| `GOOGLE_OAUTH_CLIENT_ID` | `GOOGLE_SIGNIN_CLIENT_ID` |
| `YOUTUBE_SA_JSON` | `YOUTUBE_SERVICE_ACCOUNT_JSON` |
| `KAGGLE_KEY` | `KAGGLE_API_KEY` |
| `AQ_ARTA_REPLY_TOKEN` | `BOT_ARTA_TOKEN` |
| `AQ_ARTAMAIL_TOKEN` | `BOT_ARTAMAIL_TOKEN` |
| `AQ_ALUMNI_INGEST_TOKEN` | `BOT_ARTASEARCH_TOKEN` |
| `AQ_WORKER_TOKEN` | `BOT_WORKER_TOKEN` |
| `AQ_TURN_SECRET` | `ARTA_RELAY_SECRET` |
| `AQ_TURN_URL` | `ARTA_RELAY_URL` |
| `AQ_TURN_URL_TOOLS` | `ARTA_TOOLS_URL` |
| `AQ_BROKER_URL` | `ARTA_BROKER_URL` |
| `AQ_SHELL_URL` | `ARTA_SHELL_URL` |
| `AQ_TASK_SYNC_KEY` | `TASK_SYNC_KEY` |
| `AQ_CASHOUT_FROZEN` | `FLAG_CASHOUT_FROZEN` |
| `AQ_ALLOW_PASSWORD_LOGIN` | `FLAG_ALLOW_PASSWORD_LOGIN` |
| `AQ_TURN_URL_TOOLS_<TIER>` | `ARTA_TOOLS_URL_<TIER>` |
| `AQ_TURN_URL_<TIER>` | `ARTA_RELAY_URL_<TIER>` |

## Removed — no production code reads these

A stored value for one of these appears under **Unused — safe to forget** on AQ Security, never alarms, and is removed by **Forget** (one row) or **Forget all unused** (every unused row; each name is written to the audit log). An old-name copy whose new name already holds its own value is listed there too.

| Name | Why |
|---|---|
| `GOOGLE_OAUTH_CLIENT_SECRET` | No production code reads it: Google sign-in needs only the client ID, and the Meet integration it served is gone (its helper tools/google_oauth.mjs was removed too). |
| `GOOGLE_OAUTH_REFRESH_TOKEN` | No production code reads it (the Calendar/Meet integration is gone). Also revoke it at myaccount.google.com → Security → Third-party access. |
| `HF_TOKEN` | HuggingFace was removed on 2026-08-02. Also delete the token at huggingface.co/settings/tokens. |
| `RECAPTCHA_SECRET` | No code reads it: sign-in is email code + Google + passkeys, with no reCAPTCHA check. |
