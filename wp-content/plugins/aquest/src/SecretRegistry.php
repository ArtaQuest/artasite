<?php
namespace AQ;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * THE list of secrets and settings the platform reads — one place, grouped by purpose.
 *
 * Who does what:
 *   SecretRegistry (this file) — DEFINITIONS only: name, group, purpose, tier, who reads it, where to
 *                                get/rotate it at the issuer, what breaks without it, old names.
 *   Secrets                    — RESOLUTION: Secrets::get('NAME') → vault, then env, then wp-config.
 *   Vault                      — STORAGE: the encrypted vault file + the wp-admin → AQ Security page.
 *   Watchdog                   — ALARMS: compromised, vault-file tamper, leaks, traps (no age-based rotation due).
 * docs/SECRETS.md is GENERATED from this file (php wp-content/plugins/aquest/tools/secrets-doc.php
 * --write) and preflight fails when the two disagree, so the page, the code and the doc never drift.
 *
 * Rule for adding a key: every NAME here must be read by code that runs on artaquest.com (a page,
 * a cron job, or a route an outside bot calls). A local script reads its own environment variable
 * and is not listed. No "AQ_" prefix (operator 2026-10-26: redundant).
 *
 * TIER → importance label (operator 2026-11-06: ONE yearly reminder for all major keys on the T2
 * tax filing date, typically 30 June; no per-key age alarms in AQ Security / Watchdog):
 *   critical — moves money, sends mail as us, or writes our storage/Cloudflare account
 *   standard — one bot, one route, or one integration
 *   low      — a narrow token that only publishes our own public work, or reads public data
 *   none     — not a credential: an identifier, address, endpoint, publishable key or flag
 * ROTATE days are all 0: the vault page and Watchdog never flag "rotation due" from age.
 * Rotate the major credentials together when the Foundation T2 is due; the reminder lives
 * outside this page (external yearly reminder). Still rotate immediately if a value may be leaked.
 * NEED: 'required' (Health fails without it) · 'optional' · or ANOTHER NAME that covers the same need.
 */
final class SecretRegistry {

	const ROTATE = [ 'critical' => 0, 'standard' => 0, 'low' => 0, 'none' => 0 ]; // age clock off; annual T2 reminder is outside the vault

	/** Order = page order. GROUP => one line about the group. */
	const GROUPS = [
		'Payments'          => 'Stripe — coin purchases, donations, cash-outs.',
		'Email'             => 'Platform mail goes out through Azure (ACS); SMTP is the fallback. Either one is enough.',
		'Cloudflare'        => 'Media storage on R2 (bucket artaquest-media) and the account API token. All four storage values switch uploads to R2; with any one missing, files stay on this server.',
		'Calls'             => 'Relay for room video calls when a direct connection fails. A Cloudflare TURN key OR a static TURN server; neither = direct (STUN) only.',
		'Google'            => 'Google sign-in and YouTube.',
		'Integrations'      => 'Publishing our work to Kaggle, GitHub gists and Zenodo.',
		'Feeds'             => 'Optional social feeds for the marketplace page. Dormant until set.',
		'Social publishing' => 'Admin-only and auto-publish credentials for official ArtaQuest pages/channels only (never @artafather YOUTUBE_LIVE_* or personal accounts; IG_USER_ID is shared from Feeds).',
		'Bot tokens'        => 'Tokens WE mint (openssl rand -hex 32). Each unlocks one set of routes for one outside bot; the same value is set on the bot\'s host.',
		'Arta relay'        => 'Where Arta turns and ArtaShell sessions are sent (endpoints, not credentials) and the secret that signs them.',
		'Encryption'        => 'Keys for data we encrypt ourselves.',
		'Flags'             => 'Switches: set = on. Not credentials.',
	];

	/**
	 * NAME => [ group, tier, need, purpose, used by (file · route · bot), issuer (where to get/rotate + scopes), breaks when missing ]
	 */
	const KEYS = [
		// ── Payments ────────────────────────────────────────────────────────────────────────────
		'STRIPE_SECRET_KEY' => [ 'Payments', 'critical', 'required',
			'Stripe live secret key (sk_live_…) — server-side calls for coin purchases, donations and cash-outs.',
			'Stripe.php, Economy.php, Extra.php · checkout + cash-out routes',
			'dashboard.stripe.com → Developers → API keys → Roll secret key (or a restricted key with Checkout Sessions, PaymentIntents, Payouts/Transfers write).',
			'Paid checkout, donations and cash-outs are off (Stripe::enabled() is false).' ],
		'STRIPE_WEBHOOK_SECRET' => [ 'Payments', 'critical', 'required',
			'Stripe webhook signing secret (whsec_…) — proves a payment event really came from Stripe.',
			'Stripe.php, Extra::stripe_webhook · POST /aq/v1/stripe/webhook',
			'dashboard.stripe.com → Developers → Webhooks → the artaquest.com/wp-json/aq/v1/stripe/webhook endpoint → Roll secret.',
			'Payment events are rejected, so paid coins are not credited.' ],
		'STRIPE_PUBLISHABLE_KEY' => [ 'Payments', 'none', 'required',
			'Stripe publishable key (pk_live_…) — public by design, sent to browsers. Replace it when the secret key is rolled.',
			'Stripe.php, Extra.php · checkout page',
			'dashboard.stripe.com → Developers → API keys.',
			'The browser cannot open Stripe checkout.' ],

		// ── Email ───────────────────────────────────────────────────────────────────────────────
		'MAIL_ACS_CONNECTION' => [ 'Email', 'critical', 'MAIL_SMTP_PASSWORD',
			'Azure Communication Services connection string (endpoint=…;accesskey=…) — main sender for all platform email.',
			'Mailer.php · every outgoing email (sign-in codes, alerts, notices)',
			'portal.azure.com → the Communication Services resource → Settings → Keys → Regenerate the secondary key, switch to it, then regenerate the primary.',
			'Mail falls back to SMTP; with SMTP unset too, sign-in codes and alerts are not delivered.' ],
		'MAIL_ACS_SENDER' => [ 'Email', 'none', 'optional',
			'Verified ACS sender address, e.g. DoNotReply@mail.artaquest.org.',
			'Mailer.php',
			'portal.azure.com → Email Communication Service → the mail.artaquest.org domain → MailFrom addresses.',
			'The default DoNotReply@ address is used.' ],
		'MAIL_SMTP_PASSWORD' => [ 'Email', 'critical', 'MAIL_ACS_CONNECTION',
			'SMTP password (app password) for the support@ mailbox — the fallback sender when ACS refuses.',
			'Mailer.php · every outgoing email when ACS is unset or fails',
			'The mailbox provider (default Google: myaccount.google.com → Security → App passwords). Revoke the old app password after.',
			'No fallback when ACS fails.' ],
		'MAIL_SMTP_HOST' => [ 'Email', 'none', 'optional', 'SMTP host. Default smtp.gmail.com.', 'Mailer.php', '—', 'Default is used.' ],
		'MAIL_SMTP_PORT' => [ 'Email', 'none', 'optional', 'SMTP port. Default 587 (STARTTLS); 465 = SSL.', 'Mailer.php', '—', 'Default is used.' ],
		'MAIL_SMTP_USER' => [ 'Email', 'none', 'optional', 'SMTP username. Default support@artaquest.org.', 'Mailer.php', '—', 'Default is used.' ],
		'MAIL_TITAN_PASSWORD' => [ 'Email', 'critical', 'optional',
			'Titan mailbox password — handed ONLY to the ArtaMail bot, which reads and sends the Titan mailboxes.',
			'Vault::rest_titan · GET /aq/v1/secret/titan · ArtaMail',
			'Titan admin panel (control.titan.email) → the mailbox → Reset password. ArtaMail picks the new one up on its next call.',
			'ArtaMail cannot log in to Titan (the route answers 404).' ],
		'MAIL_ALERTS_TO' => [ 'Email', 'none', 'optional',
			'Where security and ops alerts are emailed.', 'Mailer.php, Watchdog.php', '—', 'Alerts go to the site admin email.' ],

		// ── Cloudflare ──────────────────────────────────────────────────────────────────────────
		'CLOUDFLARE_ACCOUNT_ID' => [ 'Cloudflare', 'none', 'optional',
			'Cloudflare account ID (32 hex) that owns the R2 bucket.', 'Media.php · every upload and media URL',
			'dash.cloudflare.com → any page → Account ID (right column).', 'Uploads stay on this server.' ],
		'R2_BUCKET' => [ 'Cloudflare', 'none', 'optional',
			'R2 bucket for media: artaquest-media.', 'Media.php', 'dash.cloudflare.com → R2.', 'Uploads stay on this server.' ],
		'R2_ACCESS_KEY_ID' => [ 'Cloudflare', 'critical', 'optional',
			'R2 S3 access key ID. Rotate together with R2_SECRET_ACCESS_KEY.',
			'Media.php · uploads, avatars, media library (S3 PUT/GET/HEAD/DELETE/List/Copy)',
			'dash.cloudflare.com → R2 → Manage R2 API tokens → Create token: permission Object Read & Write, applied to bucket artaquest-media ONLY. Save both halves, then delete the old token.',
			'Uploads stay on this server; existing R2 media still serves from the CDN.' ],
		'R2_SECRET_ACCESS_KEY' => [ 'Cloudflare', 'critical', 'optional',
			'R2 S3 secret access key — the secret half of R2_ACCESS_KEY_ID.', 'Media.php', 'Shown once when the R2 API token is created (see R2_ACCESS_KEY_ID).',
			'Uploads stay on this server.' ],
		'MEDIA_CDN_URL' => [ 'Cloudflare', 'none', 'optional',
			'Public base URL media is served from (the bucket public URL or its custom domain), no trailing slash.',
			'Media.php, theme template-aq-app.php', 'dash.cloudflare.com → R2 → artaquest-media → Settings → Public access.',
			'Media URLs point at this server.' ],
		'CLOUDFLARE_API_TOKEN' => [ 'Cloudflare', 'critical', 'optional',
			'Cloudflare account API token — bucket usage on AQ Security and the bucket CORS rule.',
			'Media::usage, Media::ensure_cors',
			'dash.cloudflare.com → Manage account → Account API tokens → Create: Account › Workers R2 Storage: Edit, plus Account › Account Analytics: Read; Account resources: this account only. Delete the old token after.',
			'The storage usage card is blank. Uploads are unaffected.' ],

		// ── Calls ───────────────────────────────────────────────────────────────────────────────
		'CALLS_TURN_KEY_ID' => [ 'Calls', 'none', 'optional',
			'Cloudflare Realtime TURN key ID.', 'Rooms::ice · GET /aq/v1/rooms/ice',
			'dash.cloudflare.com → Realtime → TURN Server → Create key.', 'Calls are direct-only; some networks cannot connect.' ],
		'CALLS_TURN_KEY_TOKEN' => [ 'Calls', 'standard', 'optional',
			'Cloudflare Realtime TURN key API token (pairs with CALLS_TURN_KEY_ID).', 'Rooms::ice · GET /aq/v1/rooms/ice',
			'Shown once when the TURN key is created (see CALLS_TURN_KEY_ID).', 'As above.' ],
		'CALLS_TURN_URLS' => [ 'Calls', 'none', 'optional',
			'Static TURN server URLs, comma-separated — alternative to the Cloudflare TURN key.', 'Rooms::ice', 'Your TURN provider.', 'As above.' ],
		'CALLS_TURN_USER' => [ 'Calls', 'none', 'optional', 'Static TURN username.', 'Rooms::ice', 'Your TURN provider.', 'As above.' ],
		'CALLS_TURN_PASSWORD' => [ 'Calls', 'standard', 'optional', 'Static TURN password.', 'Rooms::ice', 'Your TURN provider.', 'As above.' ],
		'CAST_LIVE_RELAY_URL' => [ 'Calls', 'none', 'optional',
			'ArtaCast live relay address (wss://…) — the host\'s browser streams the composed interview here and the relay forwards it to YouTube.',
			'CastLive.php · POST /aq/v1/artacast/live/start',
			'Where tools/artacast-live-relay is deployed (see its README), behind TLS.',
			'Go live requires the relay. Booking still creates the YouTube broadcast.' ],
		'CAST_LIVE_RELAY_SECRET' => [ 'Calls', 'standard', 'optional',
			'Shared secret (32+ characters) sealing the one-time stream tickets the relay accepts — the same value is set on the relay.',
			'CastLive.php · POST /aq/v1/artacast/live/start',
			'Generate: openssl rand -base64 48. Set it here and as CAST_LIVE_RELAY_SECRET on the relay.',
			'As CAST_LIVE_RELAY_URL.' ],
		'ARTACAST_RELAY_TOKEN' => [ 'Calls', 'standard', 'optional',
			'Bearer token the artacast-relay VM sends to the post-production queue and the live telemetry route.',
			'CastPostQueue.php · POST /aquest/v1/cast/post/* · AQ_Cast_REST telemetry',
			'Generate: openssl rand -base64 32. Set the same value as ARTACAST_RELAY_TOKEN on the relay. It is never logged.',
			'Finished episodes stay queued and the portal does not show live pace.' ],
		'CAST_RELAY_AZ_TENANT' => [ 'Calls', 'none', 'optional',
			'Azure tenant (directory) ID of the service principal that powers the ArtaCast relay VM on and off.',
			'CastRelay.php · cron aq_cast_relay_tick · POST /aq/v1/artacast/relay/tick',
			'portal.azure.com → Microsoft Entra ID → App registrations → artacast-relay-scheduler → Directory (tenant) ID.',
			'The relay VM is not started before episodes or deallocated after them; it stays as an operator left it.' ],
		'CAST_RELAY_AZ_CLIENT_ID' => [ 'Calls', 'none', 'optional',
			'Application (client) ID of the relay scheduler\'s service principal.',
			'CastRelay.php · cron aq_cast_relay_tick',
			'App registrations → artacast-relay-scheduler → Application (client) ID.',
			'As CAST_RELAY_AZ_TENANT.' ],
		'CAST_RELAY_AZ_CLIENT_SECRET' => [ 'Calls', 'standard', 'optional',
			'Client secret of the relay scheduler\'s service principal. Its only role is the custom "ArtaCast Relay Power" (read, start, restart, deallocate) on resource group rg-artacast-relay.',
			'CastRelay.php · cron aq_cast_relay_tick',
			'App registrations → artacast-relay-scheduler → Certificates & secrets → New client secret (az ad app credential reset --id <client id> --years 2). Expires; rotate before it does.',
			'As CAST_RELAY_AZ_TENANT.' ],
		'CAST_RELAY_AZ_SUBSCRIPTION' => [ 'Calls', 'none', 'optional',
			'Azure subscription ID that holds the relay VM.',
			'CastRelay.php · cron aq_cast_relay_tick',
			'az account show --query id.',
			'As CAST_RELAY_AZ_TENANT.' ],
		'CAST_RELAY_AZ_RG' => [ 'Calls', 'none', 'optional',
			'Resource group of the relay VM (default rg-artacast-relay).',
			'CastRelay.php', 'Where the VM was created.', 'The default is used.' ],
		'CAST_RELAY_AZ_VM' => [ 'Calls', 'none', 'optional',
			'Name of the relay VM (default artacast-relay).',
			'CastRelay.php', 'Where the VM was created.', 'The default is used.' ],
		'CAST_RELAY_OPS_AZ_CLIENT_ID' => [ 'Calls', 'none', 'optional',
			'Application (client) ID of the separate relay ops service principal (Azure Managed Run Command for MCP relay logs, exec, deploy, rollback).',
			'CastRelayOps.php, Mcp.php · MCP relay_logs / relay_exec / relay_deploy / relay_rollback / relay_job',
			'App registrations → artacast-relay-ops → Application (client) ID.',
			'MCP relay ops tools return "relay ops identity not configured" and make no Azure call; power schedule is unaffected.' ],
		'CAST_RELAY_OPS_AZ_CLIENT_SECRET' => [ 'Calls', 'standard', 'optional',
			'Client secret of the separate relay ops service principal. Its only role is the custom "ArtaCast Relay Ops" (read, instanceView/read, runCommands/read+write+delete) on resource group rg-artacast-relay.',
			'CastRelayOps.php, Mcp.php · MCP relay_logs / relay_exec / relay_deploy / relay_rollback / relay_job',
			'App registrations → artacast-relay-ops → Certificates & secrets → New client secret (az ad app credential reset --id <client id> --years 2). Expires; rotate before it does.',
			'As CAST_RELAY_OPS_AZ_CLIENT_ID.' ],

		// ── Google ──────────────────────────────────────────────────────────────────────────────
		'GOOGLE_SIGNIN_CLIENT_ID' => [ 'Google', 'none', 'required',
			'Google sign-in OAuth client ID — public, embedded in the sign-in button.',
			'Auth.php, theme template-aq-app.php · sign-in page',
			'console.cloud.google.com → APIs & Services → Credentials → OAuth 2.0 Client IDs (Web).',
			'"Sign in with Google" disappears.' ],
		'YOUTUBE_SERVICE_ACCOUNT_JSON' => [ 'Google', 'standard', 'YOUTUBE_API_KEY',
			'YouTube service-account JSON key — main auth for course videos and the view monitor.',
			'YouTube.php, Offline.php · course video sync, view monitor',
			'console.cloud.google.com → IAM & Admin → Service accounts → the YouTube account → Keys → Add key (JSON); then delete the old key. YouTube Data API v3 must be enabled.',
			'Falls back to YOUTUBE_API_KEY; with neither, YouTube features answer "no_key".' ],
		'YOUTUBE_LIVE_CLIENT_ID' => [ 'Google', 'none', 'optional',
			'OAuth client ID (Web) for ArtaCast Live — the app that acts on the ArtaFather YouTube channel.',
			'CastLive.php · wp-admin → AQ Security → ArtaCast Live',
			'console.cloud.google.com → APIs & Services → Credentials → OAuth 2.0 Client IDs (Web), with YouTube Data API v3 enabled; redirect URI as shown on the ArtaCast Live page.',
			'ArtaCast bookings create no YouTube broadcast; "Connect YouTube" is disabled.' ],
		'YOUTUBE_LIVE_CLIENT_SECRET' => [ 'Google', 'standard', 'optional',
			'OAuth client secret for YOUTUBE_LIVE_CLIENT_ID.',
			'CastLive.php',
			'Same OAuth client (see YOUTUBE_LIVE_CLIENT_ID) → Client secrets → Add secret; then delete the old one.',
			'As YOUTUBE_LIVE_CLIENT_ID.' ],
		'YOUTUBE_LIVE_REFRESH_TOKEN' => [ 'Google', 'standard', 'optional',
			'Refresh token for the ArtaFather channel (scope youtube) — written by "Connect YouTube", never typed by hand.',
			'CastLive.php · booking, Go live / End live',
			'wp-admin → AQ Security → ArtaCast Live → Connect YouTube, signed in as the channel owner. Revoke at myaccount.google.com → Security → Third-party access.',
			'New ArtaCast bookings get no broadcast.' ],
		'YOUTUBE_API_KEY' => [ 'Google', 'low', 'YOUTUBE_SERVICE_ACCOUNT_JSON',
			'YouTube Data API key — read-only public data; alternative to the service account, and the marketplace video feed.',
			'YouTube.php, Extra.php (marketplace)',
			'console.cloud.google.com → APIs & Services → Credentials → API key, restricted to YouTube Data API v3.',
			'Marketplace videos are hidden; YouTube features need the service account.' ],
		'DRIVE_ARCHIVE_SERVICE_ACCOUNT_JSON' => [ 'Google', 'standard', 'optional',
			'Google Drive service-account JSON key used to archive a user\'s account data before permanent deletion.',
			'DriveArchive.php, Account.php, SeedProfiles.php · account deletion and unclaimed-profile takedown',
			'console.cloud.google.com → IAM & Admin → Service accounts → create/select the archive service account → Keys → Add key (JSON). Share the target Drive folder with the service account email (Editor).',
			'Account deletion skips Drive archival when DRIVE_ARCHIVE_FAIL_MODE is open (default), or aborts with 503 when fail_closed.' ],
		'DRIVE_ARCHIVE_FOLDER_ID' => [ 'Google', 'none', 'optional',
			'Google Drive folder ID where account-deletion archive bundles are uploaded.',
			'DriveArchive.php · account deletion and unclaimed-profile takedown',
			'drive.google.com → open the archive folder → copy the folder ID from the URL.',
			'As DRIVE_ARCHIVE_SERVICE_ACCOUNT_JSON.' ],
		'DRIVE_ARCHIVE_FAIL_MODE' => [ 'Google', 'none', 'optional',
			'Failure mode when Drive archival is unavailable during account deletion: "fail_open" (default) or "fail_closed" (abort deletion with 503).',
			'DriveArchive.php',
			'Set to fail_closed in AQ Security to require archival before purge; leave unset for fail_open.',
			'Defaults to fail_open.' ],

		// ── Integrations ────────────────────────────────────────────────────────────────────────
		'KAGGLE_TOKEN' => [ 'Integrations', 'low', 'optional',
			'Kaggle API token (KGAT_…) — dataset cards and reading public kernels.',
			'Kaggle.php, Extra.php, Kernel.php',
			'kaggle.com/settings → API → Generate New Token; expire the old one.',
			'Kaggle cards and kernel runs are off.' ],
		'KAGGLE_API_KEY' => [ 'Integrations', 'standard', 'optional',
			'Kaggle legacy API key — needed to PUSH notebooks as kernels (HTTP Basic with KAGGLE_USERNAME).',
			'Kaggle.php · notebook → kernel push',
			'kaggle.com/settings → API → Create Legacy API Key (kaggle.json “key”). Expire the old one.',
			'Notebook pushes use KAGGLE_TOKEN, which Kaggle refuses for writes.' ],
		'KAGGLE_USERNAME' => [ 'Integrations', 'none', 'optional',
			'Kaggle account the API key belongs to. Default artafather.', 'Kaggle.php', 'kaggle.json “username”.', 'Default is used.' ],
		'GITHUB_GIST_TOKEN' => [ 'Integrations', 'low', 'optional',
			'GitHub token with ONLY the `gist` scope — mirrors submitted notebooks to public gists (one-click Colab).',
			'Gist.php, Kernel.php',
			'github.com/settings/tokens → Generate new token (classic) → scope: gist only. Delete the old token.',
			'No gist mirror / Colab button.' ],
		'ZENODO_TOKEN' => [ 'Integrations', 'low', 'optional',
			'Zenodo personal token (deposit:write + deposit:actions) — mints DOIs for published research, notebooks and demos.',
			'Science.php, Notebook.php, Demo.php · publish flows',
			'zenodo.org/account/settings/applications → Personal access tokens → New token with deposit:write and deposit:actions. Delete the old one.',
			'Published work gets no DOI.' ],
		'INSTAGRAM_APP_ID' => [ 'Integrations', 'none', 'optional',
			'Instagram OAuth app ID for "Continue with Instagram" and unclaimed-profile claiming.',
			'InstagramAuth.php · GET /aq/v1/auth/instagram/start, GET /aq/v1/auth/instagram/callback',
			'developers.facebook.com → the Meta app → Instagram → API setup with Instagram login → App ID.',
			'Instagram OAuth redirects back with claim_error=unavailable; bio-code claiming remains available.' ],
		'INSTAGRAM_APP_SECRET' => [ 'Integrations', 'standard', 'optional',
			'Instagram OAuth app secret (pairs with INSTAGRAM_APP_ID).',
			'InstagramAuth.php · GET /aq/v1/auth/instagram/callback',
			'developers.facebook.com → the Meta app → Instagram → API setup with Instagram login → App secret.',
			'As INSTAGRAM_APP_ID.' ],

		// ── Feeds (dormant until set) ───────────────────────────────────────────────────────────
		'X_BEARER_TOKEN' => [ 'Feeds', 'low', 'optional',
			'X (Twitter) app-only bearer token — images/videos feed on the marketplace (read-only; cannot publish).', 'Extra.php (marketplace)',
			'developer.x.com → Projects & Apps → the app → Keys and tokens → Bearer token (Regenerate).', 'That feed is hidden.' ],
		'REDDIT_CLIENT_ID' => [ 'Feeds', 'none', 'optional',
			'Reddit app client ID — educational subreddit feed.', 'Extra.php (marketplace)', 'reddit.com/prefs/apps → a “script” app.', 'That feed is hidden.' ],
		'REDDIT_CLIENT_SECRET' => [ 'Feeds', 'low', 'optional',
			'Reddit app client secret (pairs with REDDIT_CLIENT_ID).', 'Extra.php (marketplace)', 'reddit.com/prefs/apps → the app → secret.', 'That feed is hidden.' ],
		'IG_ACCESS_TOKEN' => [ 'Feeds', 'low', 'optional',
			'Instagram Graph API token for our own account’s media (read-only marketplace feed).', 'Extra.php (marketplace)', 'developers.facebook.com → the app → Instagram Graph API → long-lived token.', 'That feed is hidden.' ],
		'IG_USER_ID' => [ 'Feeds', 'none', 'optional',
			'Instagram business account ID (pairs with IG_ACCESS_TOKEN for feed and IG_PUBLISH_ACCESS_TOKEN for Reels publishing).', 'Extra.php (marketplace), LyricVideoPublisher.php', 'Graph API Explorer → me/accounts.', 'That feed is hidden and Instagram Reels publishing returns not_connected.' ],
		'LINKEDIN_ACCESS_TOKEN' => [ 'Feeds', 'low', 'optional',
			'LinkedIn token for our organisation’s posts.', 'Extra.php (marketplace)', 'linkedin.com/developers → the app → Auth → token.', 'That feed is hidden.' ],

		// ── Social publishing (official ArtaQuest pages/channels only, #349, #355) ──────────────
		'YOUTUBE_ARTAQUEST_CLIENT_ID' => [ 'Social publishing', 'none', 'optional',
			'OAuth client ID (Web) for the official ArtaQuest YouTube channel (separate from ArtaCast Live YOUTUBE_LIVE_CLIENT_ID on @artafather).',
			'LyricVideoPublisher.php · POST /aq/v1/studio/lyric-video/publish · auto-publish',
			'console.cloud.google.com → APIs & Services → Credentials → OAuth 2.0 Client IDs (Web), with YouTube Data API v3 enabled.',
			'YouTube and YouTube Shorts auto-publishing returns not_connected (never falls back to YOUTUBE_LIVE_*).' ],
		'YOUTUBE_ARTAQUEST_CLIENT_SECRET' => [ 'Social publishing', 'standard', 'optional',
			'OAuth client secret for YOUTUBE_ARTAQUEST_CLIENT_ID (official ArtaQuest YouTube channel).',
			'LyricVideoPublisher.php · POST /aq/v1/studio/lyric-video/publish · auto-publish',
			'Same OAuth client (see YOUTUBE_ARTAQUEST_CLIENT_ID) → Client secrets → Add secret; then delete the old one.',
			'As YOUTUBE_ARTAQUEST_CLIENT_ID.' ],
		'YOUTUBE_ARTAQUEST_REFRESH_TOKEN' => [ 'Social publishing', 'standard', 'optional',
			'OAuth refresh token (scope youtube.upload) for the official ArtaQuest YouTube channel only (never @artafather).',
			'LyricVideoPublisher.php · POST /aq/v1/studio/lyric-video/publish · auto-publish',
			'Authorize YOUTUBE_ARTAQUEST_CLIENT_ID signed in as the official ArtaQuest channel owner with offline access; revoke at myaccount.google.com → Security → Third-party access.',
			'YouTube and YouTube Shorts auto-publishing returns not_connected (never falls back to YOUTUBE_LIVE_*).' ],
		'IG_PUBLISH_ACCESS_TOKEN' => [ 'Social publishing', 'standard', 'optional',
			'Instagram Graph API long-lived token with instagram_content_publish permission (pairs with IG_USER_ID). Separate from read-only IG_ACCESS_TOKEN.',
			'LyricVideoPublisher.php · POST /aq/v1/studio/lyric-video/publish',
			'developers.facebook.com → the Meta app → Instagram Graph API → long-lived token with instagram_content_publish and pages_read_engagement scopes.',
			'One-click Instagram Reels publishing returns not_connected.' ],
		'FB_PAGE_ID' => [ 'Social publishing', 'none', 'optional',
			'Official ArtaQuest Facebook Page ID (pairs with FB_PAGE_ACCESS_TOKEN).',
			'LyricVideoPublisher.php · POST /aq/v1/studio/lyric-video/publish',
			'facebook.com → Page → About → Page transparency (or Graph API Explorer → me/accounts).',
			'One-click Facebook video publishing returns not_connected.' ],
		'FB_PAGE_ACCESS_TOKEN' => [ 'Social publishing', 'standard', 'optional',
			'Facebook Page access token with pages_manage_posts and publish_video permissions (pairs with FB_PAGE_ID).',
			'LyricVideoPublisher.php · POST /aq/v1/studio/lyric-video/publish',
			'developers.facebook.com → Graph API Explorer → select the official Page → generate long-lived Page token with pages_manage_posts and publish_video.',
			'One-click Facebook video publishing returns not_connected.' ],
		'X_PUBLISH_ACCESS_TOKEN' => [ 'Social publishing', 'standard', 'optional',
			'X (Twitter) OAuth 2.0 user-context access token with tweet.write, tweet.read, users.read, and media.write scopes. App-only X_BEARER_TOKEN cannot publish.',
			'LyricVideoPublisher.php · POST /aq/v1/studio/lyric-video/publish',
			'developer.x.com → Projects & Apps → User authentication settings (OAuth 2.0 with Read and Write + media.write) → authorize the official account.',
			'Falls back to X_PUBLISH_REFRESH_TOKEN + X_PUBLISH_CLIENT_ID; with neither set, X publishing returns not_connected.' ],
		'X_PUBLISH_CLIENT_ID' => [ 'Social publishing', 'none', 'optional',
			'X (Twitter) OAuth 2.0 client ID for refreshing the official ArtaQuest X publishing token (pairs with X_PUBLISH_REFRESH_TOKEN).',
			'LyricVideoPublisher.php · POST /aq/v1/studio/lyric-video/publish · auto-publish',
			'developer.x.com → Projects & Apps → the app → Keys and tokens → OAuth 2.0 Client ID.',
			'X OAuth refresh is off; falls back to short-lived X_PUBLISH_ACCESS_TOKEN if set.' ],
		'X_PUBLISH_CLIENT_SECRET' => [ 'Social publishing', 'standard', 'optional',
			'Optional X (Twitter) OAuth 2.0 client secret for confidential apps (sent via HTTP Basic auth during refresh; leave unset for public PKCE apps).',
			'LyricVideoPublisher.php · POST /aq/v1/studio/lyric-video/publish · auto-publish',
			'developer.x.com → Projects & Apps → the app → Keys and tokens → OAuth 2.0 Client Secret.',
			'X token refresh sends client_id without Basic auth (public client mode).' ],
		'X_PUBLISH_REFRESH_TOKEN' => [ 'Social publishing', 'standard', 'optional',
			'X (Twitter) OAuth 2.0 refresh token with offline.access, tweet.write, tweet.read, users.read, and media.write scopes. Rotated tokens are persisted back to AQ Security automatically.',
			'LyricVideoPublisher.php · POST /aq/v1/studio/lyric-video/publish · auto-publish',
			'Authorize X_PUBLISH_CLIENT_ID as the official ArtaQuest X account with offline.access scope.',
			'X publishing cannot refresh expired access tokens; falls back to X_PUBLISH_ACCESS_TOKEN if set, else returns not_connected.' ],
		'BLUESKY_HANDLE' => [ 'Social publishing', 'none', 'optional',
			'Official ArtaQuest Bluesky handle or DID (e.g. artaquest.bsky.social; pairs with BLUESKY_APP_PASSWORD).',
			'LyricVideoPublisher.php · POST /aq/v1/studio/lyric-video/publish',
			'bsky.app → Settings → Account handle.',
			'One-click Bluesky video publishing returns not_connected.' ],
		'BLUESKY_APP_PASSWORD' => [ 'Social publishing', 'standard', 'optional',
			'Bluesky App Password for official video posts (never the main account password; pairs with BLUESKY_HANDLE).',
			'LyricVideoPublisher.php · POST /aq/v1/studio/lyric-video/publish',
			'bsky.app → Settings → Privacy and security → App passwords → Add App Password. Revoke the old one after.',
			'One-click Bluesky video publishing returns not_connected.' ],
		'TIKTOK_ACCESS_TOKEN' => [ 'Social publishing', 'standard', 'optional',
			'TikTok Content Posting API v2 OAuth 2.0 access token (video.publish scope, 24h TTL) for the official ArtaQuest TikTok account. Refreshed automatically when TIKTOK_REFRESH_TOKEN + TIKTOK_CLIENT_KEY + TIKTOK_CLIENT_SECRET are set.',
			'LyricVideoPublisher.php · POST /aq/v1/studio/lyric-video/publish · auto-publish',
			'developers.tiktok.com → the app → Content Posting API → authorize the official ArtaQuest account with video.publish scope.',
			'Falls back to refreshing via TIKTOK_REFRESH_TOKEN + TIKTOK_CLIENT_KEY + TIKTOK_CLIENT_SECRET; with neither set, TikTok publishing returns not_connected.' ],
		'TIKTOK_CLIENT_KEY' => [ 'Social publishing', 'none', 'optional',
			'TikTok OAuth v2 client key for refreshing the official ArtaQuest TikTok publishing token (pairs with TIKTOK_CLIENT_SECRET and TIKTOK_REFRESH_TOKEN).',
			'LyricVideoPublisher.php · POST /aq/v1/studio/lyric-video/publish · auto-publish',
			'developers.tiktok.com → Manage apps → the official ArtaQuest app → Client key.',
			'TikTok OAuth refresh is off; falls back to short-lived TIKTOK_ACCESS_TOKEN if set.' ],
		'TIKTOK_CLIENT_SECRET' => [ 'Social publishing', 'standard', 'optional',
			'TikTok OAuth v2 client secret for refreshing the official ArtaQuest TikTok publishing token (pairs with TIKTOK_CLIENT_KEY and TIKTOK_REFRESH_TOKEN).',
			'LyricVideoPublisher.php · POST /aq/v1/studio/lyric-video/publish · auto-publish',
			'developers.tiktok.com → Manage apps → the official ArtaQuest app → Client secret.',
			'TikTok OAuth refresh is off; falls back to short-lived TIKTOK_ACCESS_TOKEN if set.' ],
		'TIKTOK_REFRESH_TOKEN' => [ 'Social publishing', 'standard', 'optional',
			'TikTok OAuth v2 refresh token (365-day TTL, video.publish scope) for refreshing expired 24h access tokens automatically. Updated access and rotated refresh tokens are persisted back to AQ Security.',
			'LyricVideoPublisher.php · POST /aq/v1/studio/lyric-video/publish · auto-publish',
			'Authorize TIKTOK_CLIENT_KEY as the official ArtaQuest TikTok account with video.publish scope.',
			'TikTok publishing cannot refresh expired access tokens; falls back to TIKTOK_ACCESS_TOKEN if set, else returns not_connected.' ],
		'SOUNDCLOUD_ACCESS_TOKEN' => [ 'Social publishing', 'standard', 'optional',
			'SoundCloud OAuth 2.1 access token (~1h TTL) for uploading audio tracks to the official ArtaQuest SoundCloud account. Refreshed automatically when SOUNDCLOUD_CLIENT_ID + SOUNDCLOUD_CLIENT_SECRET + SOUNDCLOUD_REFRESH_TOKEN are set.',
			'LyricVideoPublisher.php · POST /aq/v1/studio/lyric-video/publish · auto-publish',
			'soundcloud.com/you/apps → authorize the official ArtaQuest SoundCloud account and store the OAuth access token here.',
			'Falls back to refreshing via SOUNDCLOUD_CLIENT_ID + SOUNDCLOUD_CLIENT_SECRET + SOUNDCLOUD_REFRESH_TOKEN; with neither set, SoundCloud audio publishing returns not_connected.' ],
		'SOUNDCLOUD_CLIENT_ID' => [ 'Social publishing', 'none', 'optional',
			'SoundCloud OAuth 2.1 client ID for refreshing the official ArtaQuest SoundCloud publishing token (pairs with SOUNDCLOUD_CLIENT_SECRET and SOUNDCLOUD_REFRESH_TOKEN).',
			'LyricVideoPublisher.php · POST /aq/v1/studio/lyric-video/publish · auto-publish',
			'soundcloud.com/you/apps → ArtaQuest app → Client ID.',
			'SoundCloud OAuth auto-refresh is off; falls back to short-lived SOUNDCLOUD_ACCESS_TOKEN if set.' ],
		'SOUNDCLOUD_CLIENT_SECRET' => [ 'Social publishing', 'standard', 'optional',
			'SoundCloud OAuth 2.1 client secret for refreshing the official ArtaQuest SoundCloud publishing token (pairs with SOUNDCLOUD_CLIENT_ID and SOUNDCLOUD_REFRESH_TOKEN).',
			'LyricVideoPublisher.php · POST /aq/v1/studio/lyric-video/publish · auto-publish',
			'soundcloud.com/you/apps → ArtaQuest app → Client Secret.',
			'SoundCloud OAuth auto-refresh is off; falls back to short-lived SOUNDCLOUD_ACCESS_TOKEN if set.' ],
		'SOUNDCLOUD_REFRESH_TOKEN' => [ 'Social publishing', 'standard', 'optional',
			'SoundCloud OAuth 2.1 single-use refresh token for automatically refreshing expired ~1h access tokens. Rotated access and refresh tokens are persisted back to AQ Security under a lock.',
			'LyricVideoPublisher.php · POST /aq/v1/studio/lyric-video/publish · auto-publish',
			'Authorize SOUNDCLOUD_CLIENT_ID as the official ArtaQuest SoundCloud account and store the initial refresh_token here.',
			'SoundCloud publishing cannot refresh expired access tokens; falls back to SOUNDCLOUD_ACCESS_TOKEN if set, else returns not_connected.' ],
		'LINKEDIN_ORG_URN' => [ 'Social publishing', 'none', 'optional',
			'Official ArtaQuest LinkedIn organization URN (must match urn:li:organization:<id>; personal urn:li:person:* profiles are rejected).',
			'LyricVideoPublisher.php · auto-publish',
			'linkedin.com → ArtaQuest Company Page Admin URL (numeric organization ID) formatted as urn:li:organization:<id>.',
			'LinkedIn organization publishing returns not_connected.' ],
		'LINKEDIN_PUBLISH_ACCESS_TOKEN' => [ 'Social publishing', 'standard', 'optional',
			'LinkedIn OAuth 2.0 access token with w_organization_social scope (pairs with LINKEDIN_ORG_URN). Separate from read-only LINKEDIN_ACCESS_TOKEN.',
			'LyricVideoPublisher.php · auto-publish',
			'linkedin.com/developers → the app → Auth → OAuth 2.0 token with w_organization_social for an ArtaQuest Company Page admin.',
			'LinkedIn organization publishing returns not_connected.' ],

		// ── Bot tokens ──────────────────────────────────────────────────────────────────────────
		'BOT_ARTA_TOKEN' => [ 'Bot tokens', 'standard', 'optional',
			'Token the Arta brain sends (X-Arta-Token) to claim @arta mentions and post replies. ≥32 chars; same value as ARTA_REPLY_TOKEN on the brain.',
			'Arta.php · POST /aq/v1/arta/* · Arta brain (arta-brain/)',
			'Mint: openssl rand -hex 32. Set it here AND in the brain’s env, then restart the brain.',
			'Mentions queue but nobody answers them.' ],
		'BOT_ARTAMAIL_TOKEN' => [ 'Bot tokens', 'standard', 'optional',
			'Token ArtaMail sends to its ONE route, GET /aq/v1/secret/titan. ≥32 chars; not the Titan password.',
			'Vault::rest_titan · GET /aq/v1/secret/titan · ArtaMail',
			'Mint: openssl rand -hex 32. Set it here AND in ArtaMail’s config.',
			'ArtaMail gets 401 and cannot read or send Titan mail.' ],
		'MCP_NEON_TOKEN_HASHES' => [ 'Bot tokens', 'standard', 'optional',
			'SHA-256 hashes of the six Neon tokens for the ArtaSite MCP server, as "A:<hex>,B:<hex>,C:<hex>,D:<hex>,E:<hex>,F:<hex>". Hashes only: the plaintext tokens stay on the manager\'s machine. Unset = the MCP server refuses everyone.',
			'Mcp.php · POST /aq/v1/mcp · the Neons\' Gemini MCP connections',
			'Mint on the bot box: tools/mcp-tokens.sh (or --only <LETTER> to add one Neon without touching existing tokens; writes to /home/box/.secrets/artasite-mcp.env, mode 600, and prints only this hashes line). Paste the line here. Re-run with --rotate to rotate all six; every Neon then reconnects with its new URL.',
			'Every MCP call answers 401.' ],
		'GITHUB_MCP_TOKEN' => [ 'Bot tokens', 'standard', 'optional',
			'GitHub token the MCP server acts with on ArtaQuest/artasite: read code, create branches, commit, open/update/merge pull requests, read/write issues, read and re-run CI. One bot (the MCP server), one repository — but merging main deploys production, so scope it to ArtaQuest/artasite only.',
			'Mcp.php · POST /aq/v1/mcp (gh_* and task_* tools)',
			'github.com/settings/personal-access-tokens → Fine-grained token → Resource owner ArtaQuest → Only ArtaQuest/artasite → Contents: read and write, Issues: read and write, Pull requests: read and write, Actions: read and write, Checks: read, Metadata: read. Set an expiry and rotate with the T2 reminder.',
			'The gh_* MCP tools answer "GITHUB_MCP_TOKEN is not set".' ],
		'BOT_ARTASEARCH_TOKEN' => [ 'Bot tokens', 'standard', 'optional',
			'Token the ArtaSearch scan box sends (X-AQ-Alumni-Token) to POST /aq/v1/outreach/alumni/ingest. ≥32 chars.',
			'AlumniSearch.php · POST /aq/v1/outreach/alumni/ingest · ArtaSearch scan box',
			'Mint: openssl rand -hex 32. Set it here AND on the scan box.',
			'Alumni ingest is refused.' ],
		'BOT_WORKER_TOKEN' => [ 'Bot tokens', 'standard', 'optional',
			'Token the relay daemons send (X-AQ-Worker) to every `worker` route: relay/poll|complete|stream, translate, compete, chant, science review, shell roster. Unset = all of them closed.',
			'Rest::worker_ok, Relay.php · POST /aq/v1/relay/* · Arta relay VM, translation/review/compete daemons, ArtaShell VM',
			'Mint: openssl rand -hex 32. Set it here AND on every relay daemon (same value).',
			'Every relay daemon gets 401: Arta turns, translations, competition and science reviews, and ArtaShell rosters stop.' ],

		// ── Arta relay ──────────────────────────────────────────────────────────────────────────
		'ARTA_RELAY_SECRET' => [ 'Arta relay', 'standard', 'optional',
			'Shared HMAC secret that signs relay and ArtaShell job tokens.',
			'Relay.php, Shell.php',
			'Mint: openssl rand -hex 32. Set it here AND on the relay/shell VM.',
			'Relay and shell jobs cannot be verified.' ],
		'ARTA_RELAY_URL' => [ 'Arta relay', 'none', 'optional',
			'Default Arta turn endpoint. A tier can override it with ARTA_RELAY_URL_<TIER>.', 'Relay.php', 'Your relay VM.', 'Turns wait for a polling daemon.' ],
		'ARTA_TOOLS_URL' => [ 'Arta relay', 'none', 'optional',
			'Default Arta TOOLS endpoint when a tier has none of its own.', 'Relay.php', 'Your relay VM.', 'Tool turns use the plain relay.' ],
		'ARTA_TOOLS_URL_LOW'      => [ 'Arta relay', 'none', 'optional', 'Arta tools endpoint — Low tier.', 'Relay.php', 'Your relay VM.', 'ARTA_TOOLS_URL is used.' ],
		'ARTA_TOOLS_URL_MEDIUM'   => [ 'Arta relay', 'none', 'optional', 'Arta tools endpoint — Medium tier.', 'Relay.php', 'Your relay VM.', 'ARTA_TOOLS_URL is used.' ],
		'ARTA_TOOLS_URL_HIGH'     => [ 'Arta relay', 'none', 'optional', 'Arta tools endpoint — High tier.', 'Relay.php', 'Your relay VM.', 'ARTA_TOOLS_URL is used.' ],
		'ARTA_TOOLS_URL_XHIGH'    => [ 'Arta relay', 'none', 'optional', 'Arta tools endpoint — X-High tier.', 'Relay.php', 'Your relay VM.', 'ARTA_TOOLS_URL is used.' ],
		'ARTA_TOOLS_URL_MAX'      => [ 'Arta relay', 'none', 'optional', 'Arta tools endpoint — Max tier.', 'Relay.php', 'Your relay VM.', 'ARTA_TOOLS_URL is used.' ],
		'ARTA_TOOLS_URL_WORKFLOW' => [ 'Arta relay', 'none', 'optional', 'Arta tools endpoint — multi-agent Workflow turns.', 'Relay.php', 'Your relay VM.', 'ARTA_TOOLS_URL is used.' ],
		'ARTA_BROKER_URL' => [ 'Arta relay', 'none', 'optional',
			'Broker endpoint passed to the relay with each tools turn.', 'Relay.php', 'Your relay VM.', 'No broker is passed.' ],
		'ARTA_SHELL_URL' => [ 'Arta relay', 'none', 'optional',
			'ArtaShell endpoint (the member terminal).', 'Shell.php · /aq/v1/shell/*', 'Your shell VM.', 'ArtaShell is off.' ],

		// ── Encryption ──────────────────────────────────────────────────────────────────────────
		'TASK_SYNC_KEY' => [ 'Encryption', 'none', 'optional',
			'Optional dedicated key for ArtaTask phone-sync blobs. Do NOT rotate on a clock: changing it strands rows until phones re-upload (docs/artatask-sync.md).',
			'TaskSync.php · /aq/v1/task-sync/* · ArtaTask app',
			'Mint: openssl rand -base64 32.', 'Blobs are encrypted with a key derived from wp-config AUTH_KEY/AUTH_SALT instead.' ],

		// ── Flags ───────────────────────────────────────────────────────────────────────────────
		'FLAG_CASHOUT_FROZEN' => [ 'Flags', 'none', 'optional',
			'Set (any value) to freeze coin cash-outs during an incident.', 'Economy.php, Extra.php, Integrity.php', '—', 'Cash-outs are open (normal).' ],
		'FLAG_ALLOW_PASSWORD_LOGIN' => [ 'Flags', 'none', 'optional',
			'RECOVERY ONLY — re-enables password logins. Must stay UNSET (password hashes are public).', 'Auth.php, Health.php, Watchdog.php', '—', 'Password logins are off (normal).' ],
	];

	/** NEW NAME => [ old names ]. Every old name keeps resolving (vault, environment, wp-config). */
	const ALIASES = [
		'MAIL_ACS_CONNECTION'          => [ 'AQ_ACS_EMAIL_CONNECTION' ],
		'MAIL_ACS_SENDER'              => [ 'AQ_ACS_EMAIL_SENDER' ],
		'MAIL_SMTP_PASSWORD'           => [ 'SMTP_PASS' ],
		'MAIL_SMTP_HOST'               => [ 'SMTP_HOST' ],
		'MAIL_SMTP_PORT'               => [ 'SMTP_PORT' ],
		'MAIL_SMTP_USER'               => [ 'SMTP_USER' ],
		'MAIL_TITAN_PASSWORD'          => [ 'TITAN_PASSWORD' ],
		'MAIL_ALERTS_TO'               => [ 'OPERATOR_EMAIL' ],
		'CLOUDFLARE_ACCOUNT_ID'        => [ 'AQ_R2_ACCOUNT' ],
		'R2_BUCKET'                    => [ 'AQ_R2_BUCKET' ],
		'R2_ACCESS_KEY_ID'             => [ 'AQ_R2_KEY' ],
		'R2_SECRET_ACCESS_KEY'         => [ 'AQ_R2_SECRET' ],
		'MEDIA_CDN_URL'                => [ 'AQ_MEDIA_CDN' ],
		'CLOUDFLARE_API_TOKEN'         => [ 'AQ_CF_API_TOKEN' ],
		'CALLS_TURN_KEY_ID'            => [ 'AQ_CF_TURN_KEY_ID' ],
		'CALLS_TURN_KEY_TOKEN'         => [ 'AQ_CF_TURN_KEY_TOKEN' ],
		'CALLS_TURN_URLS'              => [ 'AQ_TURN_URLS' ],
		'CALLS_TURN_USER'              => [ 'AQ_TURN_USER' ],
		'CALLS_TURN_PASSWORD'          => [ 'AQ_TURN_PASS' ],
		'GOOGLE_SIGNIN_CLIENT_ID'      => [ 'GOOGLE_OAUTH_CLIENT_ID' ],
		'YOUTUBE_SERVICE_ACCOUNT_JSON' => [ 'YOUTUBE_SA_JSON' ],
		'KAGGLE_API_KEY'               => [ 'KAGGLE_KEY' ],
		'BOT_ARTA_TOKEN'               => [ 'AQ_ARTA_REPLY_TOKEN' ],
		'BOT_ARTAMAIL_TOKEN'           => [ 'AQ_ARTAMAIL_TOKEN' ],
		'BOT_ARTASEARCH_TOKEN'         => [ 'AQ_ALUMNI_INGEST_TOKEN' ],
		'BOT_WORKER_TOKEN'             => [ 'AQ_WORKER_TOKEN' ],
		'ARTA_RELAY_SECRET'            => [ 'AQ_TURN_SECRET' ],
		'ARTA_RELAY_URL'               => [ 'AQ_TURN_URL' ],
		'ARTA_TOOLS_URL'               => [ 'AQ_TURN_URL_TOOLS' ],
		'ARTA_BROKER_URL'              => [ 'AQ_BROKER_URL' ],
		'ARTA_SHELL_URL'               => [ 'AQ_SHELL_URL' ],
		'TASK_SYNC_KEY'                => [ 'AQ_TASK_SYNC_KEY' ],
		'FLAG_CASHOUT_FROZEN'          => [ 'AQ_CASHOUT_FROZEN' ],
		'FLAG_ALLOW_PASSWORD_LOGIN'    => [ 'AQ_ALLOW_PASSWORD_LOGIN' ],
	];

	/** Per-tier relay names built at runtime (Relay.php). The TOOLS prefix is listed first: it is the longer old prefix. */
	const ALIAS_PREFIXES = [ 'ARTA_TOOLS_URL_' => 'AQ_TURN_URL_TOOLS_', 'ARTA_RELAY_URL_' => 'AQ_TURN_URL_' ];

	/** Names NO production code reads. A stored value shows under "Unused — safe to forget" and never alarms. */
	const RETIRED = [
		'GOOGLE_OAUTH_CLIENT_SECRET' => 'No production code reads it: Google sign-in needs only the client ID, and the Meet integration it served is gone (its helper tools/google_oauth.mjs was removed too).',
		'GOOGLE_OAUTH_REFRESH_TOKEN' => 'No production code reads it (the Calendar/Meet integration is gone). Also revoke it at myaccount.google.com → Security → Third-party access.',
		'HF_TOKEN'                   => 'HuggingFace was removed on 2026-08-02. Also delete the token at huggingface.co/settings/tokens.',
		'RECAPTCHA_SECRET'           => 'No code reads it: sign-in is email code + Google + passkeys, with no reCAPTCHA check.',
		'NEON_GOOGLE_U0_EMAIL'       => 'Neon Google logins are no longer stored in AQ Security. Active Neons B-F share master-pass in Arash\'s Grok Bot vault (docs/HANDOFF-ARTACAST.md §7.1). Plugin upgrade deletes leftover values.',
		'NEON_GOOGLE_U0_PASSWORD'    => 'Neon Google logins are no longer stored in AQ Security. Active Neons B-F share master-pass in Arash\'s Grok Bot vault (docs/HANDOFF-ARTACAST.md §7.1). Plugin upgrade deletes leftover values.',
		'NEON_GOOGLE_U1_EMAIL'       => 'Neon Google logins are no longer stored in AQ Security. Active Neons B-F share master-pass in Arash\'s Grok Bot vault (docs/HANDOFF-ARTACAST.md §7.1). Plugin upgrade deletes leftover values.',
		'NEON_GOOGLE_U1_PASSWORD'    => 'Neon Google logins are no longer stored in AQ Security. Active Neons B-F share master-pass in Arash\'s Grok Bot vault (docs/HANDOFF-ARTACAST.md §7.1). Plugin upgrade deletes leftover values.',
		'NEON_GOOGLE_U2_EMAIL'       => 'Neon Google logins are no longer stored in AQ Security. Active Neons B-F share master-pass in Arash\'s Grok Bot vault (docs/HANDOFF-ARTACAST.md §7.1). Plugin upgrade deletes leftover values.',
		'NEON_GOOGLE_U2_PASSWORD'    => 'Neon Google logins are no longer stored in AQ Security. Active Neons B-F share master-pass in Arash\'s Grok Bot vault (docs/HANDOFF-ARTACAST.md §7.1). Plugin upgrade deletes leftover values.',
		'NEON_GOOGLE_U3_EMAIL'       => 'Neon Google logins are no longer stored in AQ Security. Active Neons B-F share master-pass in Arash\'s Grok Bot vault (docs/HANDOFF-ARTACAST.md §7.1). Plugin upgrade deletes leftover values.',
		'NEON_GOOGLE_U3_PASSWORD'    => 'Neon Google logins are no longer stored in AQ Security. Active Neons B-F share master-pass in Arash\'s Grok Bot vault (docs/HANDOFF-ARTACAST.md §7.1). Plugin upgrade deletes leftover values.',
		'NEON_GOOGLE_U4_EMAIL'       => 'Neon Google logins are no longer stored in AQ Security. Active Neons B-F share master-pass in Arash\'s Grok Bot vault (docs/HANDOFF-ARTACAST.md §7.1). Plugin upgrade deletes leftover values.',
		'NEON_GOOGLE_U4_PASSWORD'    => 'Neon Google logins are no longer stored in AQ Security. Active Neons B-F share master-pass in Arash\'s Grok Bot vault (docs/HANDOFF-ARTACAST.md §7.1). Plugin upgrade deletes leftover values.',
		'NEON_GOOGLE_U5_EMAIL'       => 'Neon Google logins are no longer stored in AQ Security. Active Neons B-F share master-pass in Arash\'s Grok Bot vault (docs/HANDOFF-ARTACAST.md §7.1). Plugin upgrade deletes leftover values.',
		'NEON_GOOGLE_U5_PASSWORD'    => 'Neon Google logins are no longer stored in AQ Security. Active Neons B-F share master-pass in Arash\'s Grok Bot vault (docs/HANDOFF-ARTACAST.md §7.1). Plugin upgrade deletes leftover values.',
		'NEON_GITHUB_LOGINS'         => 'The Neon Google logins route was removed. GitHub allowlist names are no longer read.',
	];

	/** Normalised spec for a name (registered or not). */
	public static function spec( $name ) {
		$k = self::KEYS[ $name ] ?? null;
		if ( ! $k ) {
			return [ 'group' => 'Other', 'tier' => 'low', 'days' => 365, 'need' => 'optional', 'alt' => '', 'desc' => '(custom — not in the registry; Forget it if nothing outside this site uses it)', 'used_by' => '', 'issuer' => '', 'breaks' => '', 'registered' => false ];
		}
		$need = $k[2];
		return [
			'group' => $k[0], 'tier' => $k[1], 'days' => self::ROTATE[ $k[1] ],
			'need' => in_array( $need, [ 'required', 'optional' ], true ) ? $need : 'alternative',
			'alt'  => in_array( $need, [ 'required', 'optional' ], true ) ? '' : $need,
			'desc' => $k[3], 'used_by' => $k[4], 'issuer' => $k[5], 'breaks' => $k[6], 'registered' => true,
		];
	}

	/** [ new name, ...old names ] for any name, old or new. */
	public static function names( $name ) {
		$name = (string) $name;
		static $rev = null;
		if ( $rev === null ) {
			$rev = [];
			foreach ( self::ALIASES as $canon => $olds ) { foreach ( $olds as $o ) { $rev[ $o ] = $canon; } }
		}
		$canon = $rev[ $name ] ?? null;
		if ( $canon === null ) {
			$canon = $name;
			foreach ( self::ALIAS_PREFIXES as $new => $old ) {
				if ( strpos( $name, $old ) === 0 && strlen( $name ) > strlen( $old ) ) { $canon = $new . substr( $name, strlen( $old ) ); break; }
			}
		}
		$out = [ $canon ];
		foreach ( self::ALIASES[ $canon ] ?? [] as $o ) { $out[] = $o; }
		foreach ( self::ALIAS_PREFIXES as $new => $old ) {
			if ( strpos( $canon, $new ) === 0 && strlen( $canon ) > strlen( $new ) ) { $out[] = $old . substr( $canon, strlen( $new ) ); }
		}
		return array_values( array_unique( $out ) );
	}
}
