# DistroKid Browser-Automation Worker (`#378`, `#435`)

Automatically submits AI music releases published on `artaquest.com` to DistroKid so they distribute to Spotify and other music streaming platforms.

## Architecture

1. **Outbox & Queue (`AQ\AutoPublishOutbox` + `AQ\DistroKid`)**:
   - Publishing an AI music track (`kind = 'music'`, `ai_generated = 1`) enqueues one idempotent row in `aq_distrokid_jobs` (`UNIQUE(track_id)`) with structured release metadata (`title`, `artist_name`, `audio_url`, `cover_url`, `songwriter_credits`, `language`, `explicit`, `ai_model`, `public_url`).
   - Audiobooks and non-AI tracks are never enqueued.
   - Unpublishing/deleting a track marks any non-published job `unpublished`.
2. **Authenticated Worker API (`/wp-json/aq/v1/autopublish/distrokid/*`)**:
   - `POST /claim` (`X-AQ-Worker` checked against `BOT_WORKER_TOKEN` in AQ Security vault): atomically claims the oldest `pending` job, minting a single-use `claim_token`.
   - `POST /status` (`X-AQ-Worker` + matching `claim_token`): updates status to `processing`, `needs_verification`, `published` (validates HTTPS DistroKid/HyperFollow URLs), or `failed` (scrubs secrets).
   - `GET /jobs` (signed-in creator sees own tracks; operator sees all jobs + counts).
   - `POST /jobs/{id}/retry` (operator-only): re-queues a `needs_verification` or `failed` job back to `pending`.
3. **Compliance & Upload Guards (`#435`)**:
   - **AI-generated disclosure (fail-closed):** Explicitly sets BOTH DistroKid AI disclosure questions (`Does this artwork contain mostly AI-generated content?` and `Does this song include AI-generated music, vocals, or lyrics?`) to **Yes**. Refuses to submit (`missing_ai_artwork_flag` / `missing_ai_song_flag`) if either control cannot be located and verified.
   - **Artist allowlist & dropdown handling:** Supports both `<select>` artist dropdowns and text `<input>` fields, enforcing the two-account brand rule: only `ArtaQuest` (default; legacy `ArtaSong`/`ArtaMusic` normalize to `ArtaQuest`) or `ArtaCEO` are permitted (`invalid_artist_name` otherwise). Fails closed with `artist_select_failed` if the dropdown lacks the allowed artist or `missing_artist_control` if no artist field exists.
   - **Mandatory agreement checkboxes:** Automatically checks DistroKid's mandatory confirmation/agreement checkboxes before submit while strictly excluding disabled checkboxes, non-mandatory checkboxes, paid Album Extras, and Mixea upsells (using label, attribute, ancestor hint, and bounded enclosing-container `sectionText` checks).
4. **2FA / Verification Pause**:
   - When DistroKid prompts for 2FA, an email security code, or CAPTCHA, the worker immediately pauses the job as `needs_verification` and does **not** retry in a loop.
   - Once an operator completes verification (and optionally saves the Playwright `DISTROKID_STORAGE_STATE` session), click **Resume** on the track or ArtaSound page to re-queue the job.

## Compliance Error Codes (Operator Triage)

| Error code | Meaning |
|---|---|
| `invalid_artist_name` | Artist name is outside `ArtaQuest` / `ArtaCEO` (after legacy `ArtaSong`/`ArtaMusic` mapping). |
| `artist_select_failed` | DistroKid `<select>` artist dropdown does not contain the allowed artist. |
| `missing_artist_control` | DistroKid upload form is missing the required artist `<select>` or `<input>` control. |
| `missing_ai_artwork_flag` | Artwork AI disclosure question could not be located or verified as **Yes**. |
| `missing_ai_song_flag` | Song AI disclosure question could not be located or verified as **Yes**. |
| `missing_agreement_checkboxes` | No mandatory DistroKid agreement checkboxes could be located and verified as checked (or a mandatory checkbox failed to stay checked). |

## Running on the Worker Host

Store credentials in a mode-600 env file outside the repository (never commit passwords or tokens):

```bash
export AQ_SITE_URL="https://artaquest.com"
export AQ_WORKER_TOKEN="<BOT_WORKER_TOKEN from AQ Security>"
export DISTROKID_EMAIL="<DistroKid account email>"
export DISTROKID_PASSWORD="<DistroKid account password>"
export DISTROKID_STORAGE_STATE="/home/box/.secrets/distrokid-state.json"

# Install Playwright on the worker host once:
npm install playwright && npx playwright install chromium

# Single poll:
node tools/distrokid-worker/worker.mjs --once

# Continuous daemon:
node tools/distrokid-worker/worker.mjs
```

## Tests

```bash
node --test tools/distrokid-worker/worker.test.mjs
php wp-content/plugins/aquest/tools/test-distrokid-worker.php
```
