#!/usr/bin/env node
/**
 * DistroKid browser-automation worker for ArtaQuest (#378, #435).
 *
 * Pulls queued `distrokid` music-release jobs from artaquest.com via the
 * authenticated worker API (`X-AQ-Worker`), submits them through DistroKid's
 * web upload flow using Playwright, and reports back the DistroKid album UUID,
 * HyperFollow URL, `needs_verification` pause state, or scrubbed error status.
 *
 * Compliance & security invariants:
 *   - Credentials (`AQ_WORKER_TOKEN`, `DISTROKID_EMAIL`, `DISTROKID_PASSWORD`)
 *     are read exclusively from environment variables (or local mode-600 env
 *     files managed outside the repo) — never hardcoded or logged.
 *   - Both AI-generated disclosure flags (artwork and song music/vocals/lyrics)
 *     are explicitly set to Yes; submission refuses (fail-closed) if either
 *     question cannot be located and set.
 *   - Two-account artist brand rule: only `ArtaQuest` (default; legacy
 *     `ArtaSong`/`ArtaMusic` map to `ArtaQuest`) or `ArtaCEO` are permitted.
 *     Any other artist name is refused with `disallowed_artist`.
 *   - Mandatory agreement checkboxes are checked automatically while paid
 *     extras and Mixea mastering are strictly excluded.
 *   - 2FA / email verification / CAPTCHA challenges pause the job cleanly as
 *     `needs_verification` instead of retrying in a loop.
 *   - Downloaded audio/cover temp files are always removed in `finally`,
 *     restricted to HTTPS (or configured site origin) with strict size caps.
 *   - Playwright storageState files are chmod 0600 on disk.
 *
 * Fail-closed compliance error codes:
 *   - `disallowed_artist` — artist is outside the `ArtaQuest` / `ArtaCEO` allowlist.
 *   - `missing_artist_option` — `<select>` artist dropdown lacks the allowed artist and no text input exists.
 *   - `missing_ai_artwork_disclosure` — artwork AI disclosure question could not be located or confirmed Yes.
 *   - `missing_ai_song_disclosure` — song AI disclosure question could not be located or confirmed Yes.
 *   - `missing_agreement_checkboxes` — no mandatory DistroKid agreement checkboxes could be confirmed.
 */

import fs from 'node:fs/promises';
import os from 'node:os';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

export const DEFAULT_SITE_URL = 'https://artaquest.com';
export const DEFAULT_POLL_MS = 30_000;
export const DISTROKID_UPLOAD_URL = 'https://distrokid.com/new/';
export const DISTROKID_SIGNIN_URL = 'https://distrokid.com/signin/';
export const MAX_AUDIO_BYTES = 150 * 1024 * 1024; // 150 MB
export const MAX_COVER_BYTES = 20 * 1024 * 1024;  // 20 MB

export const ALLOWED_ARTISTS = Object.freeze(['ArtaQuest', 'ArtaCEO']);

export const LEGACY_ARTIST_MAP = Object.freeze({
  artaquest: 'ArtaQuest',
  artasong: 'ArtaQuest',
  artamusic: 'ArtaQuest',
  artaceo: 'ArtaCEO',
});

export const AI_DISCLOSURE_QUESTIONS = Object.freeze({
  artwork: 'Does this artwork contain mostly AI-generated content?',
  song: 'Does this song include AI-generated music, vocals, or lyrics?',
});

export const DISTROKID_SELECTORS = {
  artistSelect: 'select[name="artistName"], select#artistName, select[name="artist"], select[name="bandName"], #artistSelect, #bandNameSelect',
  artist: 'input[name="artistName"], input#artistName, input[name="bandName"]',
  title: 'input[name="title"], input[name="songTitle1"], #songTitle1',
  language: 'select[name="language"], #language, select[name="albumLanguage"]',
  genre: 'select[name="genrePrimary"], #genrePrimary, select[name="genre"], #genre',
  songwriter: 'input[name="songwriter1"], input[name="writer1"]',
  explicit: 'input[name="explicit1"][value="1"], input[name="explicit"][value="yes"]',
  aiArtworkYes: 'input[type="radio"][name*="aiArtwork" i][value="1"], input[type="radio"][name*="aiArtwork" i][value="yes" i], input[type="radio"][name*="artworkAi" i][value="1"], input[type="radio"][name*="artworkAi" i][value="yes" i], input[type="radio"][name*="ai_artwork" i][value="1"], input[type="radio"][name*="ai_artwork" i][value="yes" i], #aiArtworkYes, #artworkAiYes',
  aiSongYes: 'input[type="radio"][name*="aiSong" i][value="1"], input[type="radio"][name*="aiSong" i][value="yes" i], input[type="radio"][name*="songAi" i][value="1"], input[type="radio"][name*="songAi" i][value="yes" i], input[type="radio"][name*="ai_song" i][value="1"], input[type="radio"][name*="ai_song" i][value="yes" i], input[type="radio"][name*="aiGenerated" i][value="1"], input[type="radio"][name*="aiGenerated" i][value="yes" i], #aiSongYes, #songAiYes',
  agreements: 'input[type="checkbox"][name^="chkbox"], input[type="checkbox"][name*="agree" i], input[type="checkbox"][data-mandatory="true"], input[type="checkbox"].mandatoryCheckbox',
  cover: 'input[type="file"][accept*="image"], #artwork',
  audio: 'input[type="file"][accept*="audio"], #audioFile1',
  submit: 'button[type="submit"], input[type="submit"], #doneButton',
};

const VERIFICATION_URL_RE = /\/(twofactor|2fa|verify|verification|challenge|captcha|security-check)\b/i;
const VERIFICATION_TEXT_RE = /\b(two[- ]factor|2fa|verification code|security code|enter the code|check your email|confirm it['’]s you|captcha|human verification|one[- ]time code)\b/i;
const UNCONFIRMED_DK_PATH_RE = /^\/(new|signin)(\/|$)/i;

const AI_ARTWORK_QUESTION_RE = /does\s+this\s+artwork\s+contain\s+mostly\s+ai[- ]generated\s+content/i;
const AI_SONG_QUESTION_RE = /does\s+this\s+song\s+include\s+ai[- ]generated\s+music,?\s+vocals,?\s+or\s+lyrics/i;

const PAID_EXTRA_RE = /\b(mixea|mastering|loudness\s+normali[sz]ation|store\s+maximizer|content\s+id|social\s+media\s+pack|discovery\s+pack|leave\s+a\s+legacy|shazam|dolby\s+atmos|tidal\s+master|wheel\s+of\s+playlist|album\s+extras?|paid\s+extras?)\b|\$\s*\d+(?:\.\d{2})?|\bper\s+year\b|\/yr\b/i;
const MANDATORY_AGREEMENT_LABEL_RE = /\b(i\s+have\s+read\s+and\s+agree|distribution\s+agreement|terms\s+of\s+(service|use|the\s+distrokid)|i\s+recorded\s+this\s+music|authorized\s+to\s+sell|collect\s+all\s+royalties|not\s+using\s+any\s+other\s+artist|selected\s+youtube\s+music|mandatory\s+checkbox|important\s+checkbox)\b/i;
const MANDATORY_AGREEMENT_ATTR_RE = /(^|[\s_-])(?<!(?:^|[\s_-])(?:non|not)[_-])(chkbox|agree|agreement|terms|mandatory|tos)([\s_-]|$)/i;

/**
 * Enforce the two-account ArtaQuest DistroKid artist brand rule:
 *   - Empty/whitespace defaults to `ArtaQuest`.
 *   - Legacy `ArtaSong` and `ArtaMusic` map to `ArtaQuest`.
 *   - `ArtaQuest` and `ArtaCEO` are allowed (case-insensitive).
 *   - Any other artist name is refused with `{ code: 'disallowed_artist' }`.
 */
export function normalizeAllowedArtist(raw) {
  const s = String(raw ?? '').trim();
  if (!s) return 'ArtaQuest';
  const mapped = LEGACY_ARTIST_MAP[s.toLowerCase()];
  if (mapped) return mapped;
  throw Object.assign(
    new Error(`Disallowed DistroKid artist "${s}" — only ArtaQuest or ArtaCEO are permitted.`),
    { code: 'disallowed_artist' }
  );
}

/**
 * Return true when a checkbox represents a paid extra or Mixea upsell that
 * must never be enabled during automated submission.
 */
export function isPaidExtraCheckbox({ name = '', id = '', label = '', sectionText = '' } = {}) {
  const hay = `${name} ${id} ${label} ${sectionText}`;
  return PAID_EXTRA_RE.test(hay);
}

/**
 * Return true only for mandatory DistroKid confirmation/agreement checkboxes,
 * strictly excluding paid extras and Mixea mastering.
 */
export function isMandatoryAgreementCheckbox(meta = {}) {
  if (isPaidExtraCheckbox(meta)) return false;
  if (meta?.required === true) return true;
  if (MANDATORY_AGREEMENT_LABEL_RE.test(String(meta?.label || ''))) return true;
  if (MANDATORY_AGREEMENT_ATTR_RE.test(`${meta?.name || ''} ${meta?.id || ''}`)) return true;
  return false;
}

/**
 * Detect whether a DistroKid page URL or visible text indicates a 2FA,
 * email-code, or CAPTCHA verification challenge that requires human action.
 */
export function detectVerificationChallenge(url, pageText = '') {
  const u = String(url || '');
  const t = String(pageText || '');
  if (VERIFICATION_URL_RE.test(u)) {
    return {
      needed: true,
      reason: 'DistroKid redirected to a 2FA or verification page — complete verification and resume in Studio.',
    };
  }
  const m = t.match(VERIFICATION_TEXT_RE);
  if (m) {
    return {
      needed: true,
      reason: `DistroKid requested verification (${m[0]}) — complete verification and resume in Studio.`,
    };
  }
  return { needed: false, reason: '' };
}

/**
 * Scrub secrets and credentials from any error message or log line before
 * reporting status back to artaquest.com or writing to stderr.
 */
export function scrubSecrets(text, secrets = []) {
  let out = String(text || '');
  for (const s of secrets) {
    if (typeof s === 'string' && s.length >= 4) {
      out = out.split(s).join('[REDACTED]');
    }
  }
  out = out.replace(/(Bearer\s+)[A-Za-z0-9._~+/=-]{8,}/gi, '$1[REDACTED]');
  out = out.replace(/(password|passwd|token|secret)(\s*[:=]\s*)([^\s,&;"']+)/gi, '$1$2[REDACTED]');
  return out.slice(0, 500);
}

/**
 * Validate that a URL returned from DistroKid is an HTTPS DistroKid / HyperFollow link.
 */
export function sanitizeDistroKidUrl(raw) {
  const s = String(raw || '').trim();
  if (!s) return '';
  try {
    const u = new URL(s);
    if (u.protocol !== 'https:') return '';
    const host = u.hostname.toLowerCase();
    if (
      host === 'distrokid.com' ||
      host === 'www.distrokid.com' ||
      host === 'hyperfollow.com' ||
      host === 'www.hyperfollow.com'
    ) {
      return u.toString();
    }
  } catch {
    return '';
  }
  return '';
}

/**
 * Verify that a post-submit DistroKid result contains positive confirmation of publication:
 * a non-empty album_uuid, a valid HyperFollow URL, or a valid DistroKid URL outside /new/ and /signin/.
 */
export function isConfirmedDistroKidPublish({ album_uuid = '', hyperfollow_url = '', distrokid_url = '' } = {}) {
  if (String(album_uuid || '').trim() !== '') return true;
  if (sanitizeDistroKidUrl(hyperfollow_url) !== '') return true;
  const dk = sanitizeDistroKidUrl(distrokid_url);
  if (!dk) return false;
  try {
    const u = new URL(dk);
    return !UNCONFIRMED_DK_PATH_RE.test(u.pathname || '/');
  } catch {
    return false;
  }
}

/**
 * HTTP client for the artaquest.com DistroKid worker REST endpoints.
 */
export class ArtaQuestDistroKidApi {
  constructor({ siteUrl = DEFAULT_SITE_URL, workerToken, workerId, fetchImpl = globalThis.fetch }) {
    this.siteUrl = String(siteUrl || DEFAULT_SITE_URL).replace(/\/+$/, '');
    this.workerToken = String(workerToken || '');
    this.workerId = String(workerId || `${os.hostname()}-${process.pid}`);
    this.fetch = fetchImpl;
    if (!this.workerToken) {
      throw new Error('AQ_WORKER_TOKEN is required to authenticate with artaquest.com');
    }
  }

  async _post(endpoint, body) {
    const url = `${this.siteUrl}/wp-json/aq/v1/autopublish/distrokid/${endpoint}`;
    const res = await this.fetch(url, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'X-AQ-Worker': this.workerToken,
      },
      body: JSON.stringify(body),
    });
    const text = await res.text();
    let json = null;
    try {
      json = text ? JSON.parse(text) : null;
    } catch {
      json = null;
    }
    if (!res.ok) {
      const msg = json?.message || json?.error || `HTTP ${res.status}`;
      throw new Error(`ArtaQuest API ${endpoint} failed (${res.status}): ${msg}`);
    }
    return json;
  }

  async claim() {
    const data = await this._post('claim', { worker_id: this.workerId });
    return data?.job ?? null;
  }

  async reportStatus(payload) {
    return this._post('status', payload);
  }
}

function validateAssetUrl(raw, allowedOrigin = '') {
  const s = String(raw || '').trim();
  if (!s) return '';
  let u;
  try {
    u = new URL(s);
  } catch {
    return '';
  }
  if (u.protocol === 'https:') {
    if (allowedOrigin && u.origin !== allowedOrigin) {
      return '';
    }
    return u.toString();
  }
  if (allowedOrigin && u.origin === allowedOrigin && u.protocol === 'http:') {
    return u.toString();
  }
  return '';
}

async function readBoundedBuffer(res, maxBytes, tooLargeCode) {
  const contentLen = Number(res.headers?.get?.('content-length') || 0);
  if (Number.isFinite(contentLen) && contentLen > maxBytes) {
    throw Object.assign(new Error(`Asset exceeds ${maxBytes} byte limit`), { code: tooLargeCode });
  }
  if (res.body && typeof res.body.getReader === 'function') {
    const reader = res.body.getReader();
    const chunks = [];
    let total = 0;
    while (true) {
      const { done, value } = await reader.read();
      if (done) break;
      const chunk = Buffer.from(value);
      total += chunk.length;
      if (total > maxBytes) {
        await reader.cancel().catch(() => {});
        throw Object.assign(new Error(`Asset exceeds ${maxBytes} byte limit`), { code: tooLargeCode });
      }
      chunks.push(chunk);
    }
    return Buffer.concat(chunks, total);
  }
  const buf = Buffer.from(await res.arrayBuffer());
  if (buf.length > maxBytes) {
    throw Object.assign(new Error(`Asset exceeds ${maxBytes} byte limit`), { code: tooLargeCode });
  }
  return buf;
}

/**
 * Download release audio and optional cover art into a temporary directory.
 * Restricts URLs to https: (or the configured siteUrl origin) and enforces strict byte limits.
 */
export async function downloadReleaseAssets(
  release,
  tmpDir,
  fetchImpl = globalThis.fetch,
  { allowedOrigin = '', maxAudioBytes = MAX_AUDIO_BYTES, maxCoverBytes = MAX_COVER_BYTES } = {}
) {
  const rawAudio = String(release?.audio_url || '').trim();
  if (!rawAudio) {
    throw Object.assign(new Error('Release is missing a valid audio_url'), { code: 'missing_audio' });
  }
  const audioUrl = validateAssetUrl(rawAudio, allowedOrigin);
  if (!audioUrl) {
    throw Object.assign(new Error('Release audio_url must use https: (or allowed site origin)'), {
      code: 'invalid_asset_url',
    });
  }

  const audioExt = guessExt(audioUrl, release?.audio_mime, 'mp3');
  const audioPath = path.join(tmpDir, `track.${audioExt}`);
  const audioRes = await fetchImpl(audioUrl);
  if (!audioRes.ok) {
    throw Object.assign(new Error(`Audio download failed (HTTP ${audioRes.status})`), { code: 'audio_download_failed' });
  }
  const audioBuf = await readBoundedBuffer(audioRes, maxAudioBytes, 'audio_too_large');
  if (audioBuf.length < 16) {
    throw Object.assign(new Error('Downloaded audio file is empty'), { code: 'empty_audio' });
  }
  await fs.writeFile(audioPath, audioBuf);

  let coverPath = null;
  const rawCover = String(release?.cover_url || '').trim();
  const coverUrl = validateAssetUrl(rawCover, allowedOrigin);
  if (coverUrl) {
    const coverRes = await fetchImpl(coverUrl);
    if (coverRes.ok) {
      const coverBuf = await readBoundedBuffer(coverRes, maxCoverBytes, 'cover_too_large');
      if (coverBuf.length >= 16) {
        const coverExt = guessExt(coverUrl, coverRes.headers?.get?.('content-type') || '', 'jpg');
        coverPath = path.join(tmpDir, `cover.${coverExt}`);
        await fs.writeFile(coverPath, coverBuf);
      }
    }
  }

  return { audioPath, coverPath };
}

function guessExt(url, mime, fallback) {
  const m = String(mime || '').toLowerCase();
  if (m.includes('wav')) return 'wav';
  if (m.includes('flac')) return 'flac';
  if (m.includes('mpeg') || m.includes('mp3')) return 'mp3';
  if (m.includes('png')) return 'png';
  if (m.includes('webp')) return 'webp';
  if (m.includes('jpeg') || m.includes('jpg')) return 'jpg';
  try {
    const ext = path.extname(new URL(url).pathname).replace(/^\./, '').toLowerCase();
    if (/^[a-z0-9]{2,5}$/.test(ext)) return ext;
  } catch {
    // ignore malformed url
  }
  return fallback;
}

/**
 * Select a DistroKid `<select>` option by visible label first, then value, then
 * case-insensitive option text/value match so human-readable labels like "Japanese"
 * or "J-Pop" work even when DistroKid backs options with numeric IDs.
 */
async function selectDropdownOption(page, selector, target) {
  const value = String(target || '').trim();
  if (!value) return false;
  const loc = page.locator(selector);
  if (!(await loc.count())) return false;
  const first = typeof loc.first === 'function' ? loc.first() : loc;

  if (typeof first.selectOption === 'function') {
    try {
      await first.selectOption({ label: value });
      return true;
    } catch {
      try {
        await first.selectOption({ value });
        return true;
      } catch {
        // Fall through to case-insensitive option lookup below.
      }
    }
    if (typeof first.evaluate === 'function') {
      const matched = await first
        .evaluate((el, want) => {
          const norm = String(want || '').trim().toLowerCase();
          const opts = Array.from(el?.options || []);
          const hit = opts.find(
            (o) =>
              String(o.text || '').trim().toLowerCase() === norm ||
              String(o.value || '').trim().toLowerCase() === norm
          );
          return hit ? hit.value : null;
        }, value)
        .catch(() => null);
      if (matched !== null && matched !== undefined) {
        await first.selectOption(String(matched));
        return true;
      }
    }
    return false;
  }

  if (typeof page.selectOption === 'function') {
    try {
      await page.selectOption(selector, { label: value });
      return true;
    } catch {
      await page.selectOption(selector, { value });
      return true;
    }
  }
  return false;
}

async function setSingleAiDisclosureYes(
  page,
  { selector, questionRe, otherQuestionRe = null, errorCode, questionText }
) {
  const loc = page.locator(selector);
  if (await loc.count()) {
    const first = typeof loc.first === 'function' ? loc.first() : loc;
    if (typeof first.check === 'function') {
      await first.check();
    } else if (typeof page.check === 'function') {
      await page.check(selector);
    } else if (typeof first.click === 'function') {
      await first.click();
    } else {
      throw Object.assign(
        new Error(`Unable to check AI disclosure control for "${questionText}"`),
        { code: errorCode }
      );
    }
    if (typeof first.isChecked === 'function') {
      const confirmed = await first.isChecked();
      if (!confirmed) {
        throw Object.assign(
          new Error(`AI disclosure control for "${questionText}" did not remain checked as Yes`),
          { code: errorCode }
        );
      }
    }
    return true;
  }

  if (typeof page.evaluate === 'function') {
    const domSelected = await page
      .evaluate(
        ({ source, flags, otherSource, otherFlags }) => {
          if (typeof document === 'undefined' || !document.body) return false;
          const escapeCss = (val) =>
            typeof CSS !== 'undefined' && typeof CSS.escape === 'function'
              ? CSS.escape(val)
              : String(val).replace(/["\\]/g, '\\$&');
          const re = new RegExp(source, flags);
          const otherRe = otherSource ? new RegExp(otherSource, otherFlags) : null;
          const yesRe = /^(yes|1|true)\b/i;

          const all = Array.from(document.querySelectorAll('fieldset, section, div, tr, p, label, span'));
          const matches = all.filter((el) => re.test(String(el.textContent || '')));
          matches.sort((a, b) => String(a.textContent || '').length - String(b.textContent || '').length);

          for (const node of matches) {
            let container = node;
            for (let depth = 0; depth < 5 && container; depth += 1) {
              // Stop climbing if we entered a shared container holding the other AI disclosure question.
              if (otherRe && otherRe.test(String(container.textContent || ''))) {
                break;
              }
              const radios = Array.from(container.querySelectorAll('input[type="radio"]'));
              if (radios.length > 0) {
                for (const radio of radios) {
                  let lbl = '';
                  if (radio.id) {
                    const forLbl = document.querySelector(`label[for="${escapeCss(radio.id)}"]`);
                    if (forLbl) lbl = String(forLbl.textContent || '').trim();
                  }
                  if (!lbl && typeof radio.closest === 'function' && radio.closest('label')) {
                    lbl = String(radio.closest('label').textContent || '').trim();
                  }
                  if (!lbl && radio.parentElement) {
                    lbl = String(radio.parentElement.textContent || '').trim();
                  }
                  const val = String(radio.value || '').trim();
                  if (yesRe.test(lbl) || yesRe.test(val)) {
                    if (typeof radio.click === 'function') {
                      radio.click();
                    }
                    if (!radio.checked) {
                      radio.checked = true;
                      if (typeof radio.dispatchEvent === 'function' && typeof Event === 'function') {
                        radio.dispatchEvent(new Event('input', { bubbles: true }));
                        radio.dispatchEvent(new Event('change', { bubbles: true }));
                      }
                    }
                    return radio.checked === true;
                  }
                }
              }

              const selects = Array.from(container.querySelectorAll('select'));
              if (selects.length > 0) {
                for (const sel of selects) {
                  const opt = Array.from(sel.options || []).find(
                    (o) => yesRe.test(String(o.text || '').trim()) || yesRe.test(String(o.value || '').trim())
                  );
                  if (opt) {
                    sel.value = opt.value;
                    if (typeof sel.dispatchEvent === 'function' && typeof Event === 'function') {
                      sel.dispatchEvent(new Event('input', { bubbles: true }));
                      sel.dispatchEvent(new Event('change', { bubbles: true }));
                    }
                    return sel.value === opt.value;
                  }
                }
              }

              const buttons = Array.from(container.querySelectorAll('[role="radio"], button'));
              const yesBtn = buttons.find((b) => yesRe.test(String(b.textContent || '').trim()));
              if (yesBtn) {
                if (typeof yesBtn.click === 'function') {
                  yesBtn.click();
                }
                return true;
              }

              container = container.parentElement;
            }
          }
          return false;
        },
        {
          source: questionRe.source,
          flags: questionRe.flags,
          otherSource: otherQuestionRe ? otherQuestionRe.source : '',
          otherFlags: otherQuestionRe ? otherQuestionRe.flags : 'i',
        }
      )
      .catch(() => false);

    if (domSelected) {
      return true;
    }
  }

  throw Object.assign(
    new Error(`DistroKid upload form is missing required AI disclosure question ("${questionText}") — refusing to submit.`),
    { code: errorCode }
  );
}

/**
 * Explicitly set BOTH DistroKid AI-generated disclosure flags to Yes (fail-closed):
 *   1. Artwork AI disclosure: "Does this artwork contain mostly AI-generated content?" -> Yes
 *   2. Song AI disclosure: "Does this song include AI-generated music, vocals, or lyrics?" -> Yes
 */
export async function setAiDisclosureFlags(page) {
  await setSingleAiDisclosureYes(page, {
    selector: DISTROKID_SELECTORS.aiArtworkYes,
    questionRe: AI_ARTWORK_QUESTION_RE,
    otherQuestionRe: AI_SONG_QUESTION_RE,
    errorCode: 'missing_ai_artwork_disclosure',
    questionText: AI_DISCLOSURE_QUESTIONS.artwork,
  });
  await setSingleAiDisclosureYes(page, {
    selector: DISTROKID_SELECTORS.aiSongYes,
    questionRe: AI_SONG_QUESTION_RE,
    otherQuestionRe: AI_ARTWORK_QUESTION_RE,
    errorCode: 'missing_ai_song_disclosure',
    questionText: AI_DISCLOSURE_QUESTIONS.song,
  });
  return { artwork: true, song: true };
}

/**
 * Check all mandatory DistroKid confirmation/agreement checkboxes before submit,
 * while strictly refusing to check paid extras or Mixea mastering.
 * Fails closed (`missing_agreement_checkboxes`) if no mandatory checkboxes can be confirmed.
 */
export async function checkMandatoryAgreements(page) {
  let checkedCount = 0;
  let skippedPaidExtras = 0;

  const loc = page.locator(DISTROKID_SELECTORS.agreements);
  const count = await loc.count();
  if (count > 0) {
    for (let i = 0; i < count; i += 1) {
      const box =
        typeof loc.nth === 'function'
          ? loc.nth(i)
          : typeof loc.first === 'function'
            ? loc.first()
            : loc;

      let meta = null;
      let evaluateFailed = false;
      if (typeof box.evaluate === 'function') {
        try {
          meta = await box.evaluate((el) => {
            if (!el || typeof el !== 'object') return null;
            if (
              !('name' in el) &&
              !('id' in el) &&
              !('type' in el) &&
              !('label' in el) &&
              !('disabled' in el) &&
              !('required' in el) &&
              !('sectionText' in el)
            ) {
              return null;
            }
            const escapeCss = (val) =>
              typeof CSS !== 'undefined' && typeof CSS.escape === 'function'
                ? CSS.escape(val)
                : String(val).replace(/["\\]/g, '\\$&');

            let label = String(el.label || '');
            if (!label && typeof document !== 'undefined' && el.id) {
              const forLbl = document.querySelector(`label[for="${escapeCss(el.id)}"]`);
              if (forLbl) label = String(forLbl.textContent || '').trim();
            }
            if (!label && typeof el.closest === 'function' && el.closest('label')) {
              label = String(el.closest('label').textContent || '').trim();
            }
            if (!label && el.parentElement) {
              label = String(el.parentElement.textContent || '').trim();
            }

            let sectionText = String(el.sectionText || '');
            if (!sectionText && typeof el.closest === 'function') {
              let container = el.closest('fieldset, section, tr, li, div');
              for (let depth = 0; depth < 3 && container; depth += 1) {
                const tag = String(container.tagName || '').toLowerCase();
                if (tag === 'form' || tag === 'body' || tag === 'html') break;
                const txt = String(container.textContent || '').trim();
                if (txt.length >= 15) {
                  sectionText = txt.slice(0, 500);
                  break;
                }
                container = container.parentElement;
              }
            }
            if (!sectionText && el.parentElement) {
              sectionText = String(el.parentElement.textContent || '').trim().slice(0, 500);
            }

            return {
              name: String(el.name || ''),
              id: String(el.id || ''),
              label,
              sectionText,
              required: Boolean(el.required),
              disabled: Boolean(el.disabled),
            };
          });
        } catch {
          evaluateFailed = true;
          meta = null;
        }
      }

      if (evaluateFailed) {
        continue;
      }
      if (meta) {
        if (meta.disabled) {
          continue;
        }
        if (isPaidExtraCheckbox(meta)) {
          skippedPaidExtras += 1;
          continue;
        }
        if (!isMandatoryAgreementCheckbox(meta)) {
          continue;
        }
      }

      if (typeof box.check === 'function') {
        await box.check();
      } else if (typeof page.check === 'function') {
        await page.check(DISTROKID_SELECTORS.agreements);
      } else if (typeof box.click === 'function') {
        await box.click();
      }
      checkedCount += 1;
    }
  }

  if (typeof page.evaluate === 'function') {
    const domRes = await page
      .evaluate(
        ({ paidSrc, labelSrc, attrSrc }) => {
          if (typeof document === 'undefined' || !document.body) {
            return { checked: 0, skippedPaid: 0 };
          }
          const escapeCss = (val) =>
            typeof CSS !== 'undefined' && typeof CSS.escape === 'function'
              ? CSS.escape(val)
              : String(val).replace(/["\\]/g, '\\$&');
          const paidRe = new RegExp(paidSrc, 'i');
          const labelRe = new RegExp(labelSrc, 'i');
          const attrRe = new RegExp(attrSrc, 'i');

          let checked = 0;
          let skippedPaid = 0;
          const boxes = Array.from(document.querySelectorAll('input[type="checkbox"]'));
          for (const el of boxes) {
            if (el.disabled) continue;
            let label = '';
            if (el.id) {
              const forLbl = document.querySelector(`label[for="${escapeCss(el.id)}"]`);
              if (forLbl) label = String(forLbl.textContent || '').trim();
            }
            if (!label && typeof el.closest === 'function' && el.closest('label')) {
              label = String(el.closest('label').textContent || '').trim();
            }
            if (!label && el.parentElement) {
              label = String(el.parentElement.textContent || '').trim();
            }
            let sectionText = '';
            if (typeof el.closest === 'function') {
              let container = el.closest('fieldset, section, tr, li, div');
              for (let depth = 0; depth < 3 && container; depth += 1) {
                const tag = String(container.tagName || '').toLowerCase();
                if (tag === 'form' || tag === 'body' || tag === 'html') break;
                const txt = String(container.textContent || '').trim();
                if (txt.length >= 15) {
                  sectionText = txt.slice(0, 500);
                  break;
                }
                container = container.parentElement;
              }
            }
            if (!sectionText && el.parentElement) {
              sectionText = String(el.parentElement.textContent || '').trim().slice(0, 500);
            }
            const name = String(el.name || '');
            const id = String(el.id || '');
            const hay = `${name} ${id} ${label} ${sectionText}`;
            if (paidRe.test(hay)) {
              skippedPaid += 1;
              continue;
            }
            if (el.required || labelRe.test(label) || attrRe.test(`${name} ${id}`)) {
              if (!el.checked) {
                if (typeof el.click === 'function') {
                  el.click();
                }
                if (!el.checked) {
                  el.checked = true;
                  if (typeof el.dispatchEvent === 'function' && typeof Event === 'function') {
                    el.dispatchEvent(new Event('input', { bubbles: true }));
                    el.dispatchEvent(new Event('change', { bubbles: true }));
                  }
                }
              }
              if (el.checked) {
                checked += 1;
              }
            }
          }
          return { checked, skippedPaid };
        },
        {
          paidSrc: PAID_EXTRA_RE.source,
          labelSrc: MANDATORY_AGREEMENT_LABEL_RE.source,
          attrSrc: MANDATORY_AGREEMENT_ATTR_RE.source,
        }
      )
      .catch(() => ({ checked: 0, skippedPaid: 0 }));

    checkedCount = Math.max(checkedCount, Number(domRes?.checked || 0));
    skippedPaidExtras = Math.max(skippedPaidExtras, Number(domRes?.skippedPaid || 0));
  }

  if (checkedCount === 0) {
    throw Object.assign(
      new Error('DistroKid upload form is missing mandatory agreement checkboxes — refusing to submit.'),
      { code: 'missing_agreement_checkboxes' }
    );
  }

  return { checkedCount, skippedPaidExtras };
}

/**
 * Populate DistroKid's `/new/` upload form fields from release metadata, including
 * allowlisted `artist_name` (via `<select>` dropdown or text input), `title`, `language`,
 * primary `genre`, songwriter credits, explicit flag, optional cover artwork, required audio
 * file, both fail-closed AI-generated disclosure flags, and mandatory agreement checkboxes.
 */
export async function fillDistroKidUploadForm(page, release, { audioPath = '', coverPath = null } = {}) {
  const artistName = normalizeAllowedArtist(release?.artist_name);
  const title = String(release?.title || '').trim() || 'Untitled';
  const language = String(release?.language || '').trim() || 'English';
  const genre = String(release?.genre || '').trim() || 'Electronic';
  const songwriterCredits = String(release?.songwriter_credits || '').trim();

  const artistSelectCount = await page.locator(DISTROKID_SELECTORS.artistSelect).count();
  const artistInputCount = await page.locator(DISTROKID_SELECTORS.artist).count();

  if (artistSelectCount > 0) {
    const selected = await selectDropdownOption(page, DISTROKID_SELECTORS.artistSelect, artistName);
    if (!selected) {
      let canFillText = false;
      if (artistInputCount > 0) {
        const artistLoc = page.locator(DISTROKID_SELECTORS.artist);
        const firstArtist = typeof artistLoc.first === 'function' ? artistLoc.first() : artistLoc;
        const tag =
          typeof firstArtist.evaluate === 'function'
            ? await firstArtist.evaluate((el) => String(el?.tagName || '').toLowerCase()).catch(() => '')
            : '';
        canFillText = tag !== 'select';
      }
      if (canFillText) {
        await page.fill(DISTROKID_SELECTORS.artist, artistName);
      } else {
        throw Object.assign(
          new Error(`DistroKid artist dropdown does not contain allowed artist "${artistName}"`),
          { code: 'missing_artist_option' }
        );
      }
    }
  } else if (artistInputCount > 0) {
    const artistLoc = page.locator(DISTROKID_SELECTORS.artist);
    const firstArtist = typeof artistLoc.first === 'function' ? artistLoc.first() : artistLoc;
    const tag =
      typeof firstArtist.evaluate === 'function'
        ? await firstArtist.evaluate((el) => String(el?.tagName || '').toLowerCase()).catch(() => '')
        : '';
    if (tag === 'select') {
      const selected = await selectDropdownOption(page, DISTROKID_SELECTORS.artist, artistName);
      if (!selected) {
        throw Object.assign(
          new Error(`DistroKid artist dropdown does not contain allowed artist "${artistName}"`),
          { code: 'missing_artist_option' }
        );
      }
    } else {
      await page.fill(DISTROKID_SELECTORS.artist, artistName);
    }
  }

  if (await page.locator(DISTROKID_SELECTORS.title).count()) {
    await page.fill(DISTROKID_SELECTORS.title, title);
  }
  await selectDropdownOption(page, DISTROKID_SELECTORS.language, language);
  await selectDropdownOption(page, DISTROKID_SELECTORS.genre, genre);

  if (songwriterCredits && (await page.locator(DISTROKID_SELECTORS.songwriter).count())) {
    await page.fill(DISTROKID_SELECTORS.songwriter, songwriterCredits);
  }
  if (release?.explicit) {
    if (await page.locator(DISTROKID_SELECTORS.explicit).count()) {
      await page.check(DISTROKID_SELECTORS.explicit);
    }
  }
  if (coverPath) {
    const coverInput = page.locator(DISTROKID_SELECTORS.cover);
    if (await coverInput.count()) {
      await coverInput.first().setInputFiles(coverPath);
    }
  }
  if (audioPath) {
    const audioInput = page.locator(DISTROKID_SELECTORS.audio);
    if (!(await audioInput.count())) {
      throw Object.assign(
        new Error('DistroKid upload form is missing the required audio file input'),
        { code: 'missing_upload_control' }
      );
    }
    await audioInput.first().setInputFiles(audioPath);
  }

  await setAiDisclosureFlags(page);
  await checkMandatoryAgreements(page);
}

/**
 * Default Playwright browser driver for DistroKid's web upload form.
 * Loaded lazily so unit tests run with zero browser dependencies.
 */
export class PlaywrightDistroKidDriver {
  constructor({ email, password, storageStatePath = '', headless = true }) {
    this.email = String(email || '');
    this.password = String(password || '');
    this.storageStatePath = String(storageStatePath || '');
    this.headless = Boolean(headless);
  }

  async submitRelease({ release, audioPath, coverPath }) {
    let playwright;
    try {
      playwright = await import('playwright');
    } catch {
      throw Object.assign(
        new Error('Playwright is not installed — run `npm install playwright` on the worker host.'),
        { code: 'playwright_missing' }
      );
    }

    const browser = await playwright.chromium.launch({ headless: this.headless });
    try {
      const ctxOpts = {};
      if (this.storageStatePath) {
        try {
          await fs.access(this.storageStatePath);
          ctxOpts.storageState = this.storageStatePath;
        } catch {
          // fresh session
        }
      }
      const context = await browser.newContext(ctxOpts);
      const page = await context.newPage();

      await page.goto(DISTROKID_UPLOAD_URL, { waitUntil: 'domcontentloaded', timeout: 45_000 });

      if (/\/signin/i.test(page.url())) {
        if (!this.email || !this.password) {
          return {
            status: 'needs_verification',
            note: 'DistroKid session is signed out and DISTROKID_EMAIL / DISTROKID_PASSWORD are not set.',
          };
        }
        await page.fill('input[type="email"], input[name="email"], #inputSigninEmail', this.email);
        await page.fill('input[type="password"], input[name="password"], #inputSigninPassword', this.password);
        await Promise.all([
          page.waitForNavigation({ waitUntil: 'domcontentloaded', timeout: 30_000 }).catch(() => null),
          page.click('button[type="submit"], #signinButton'),
        ]);
      }

      const bodyText = await page.evaluate(() => document.body?.innerText?.slice(0, 4000) || '');
      const check = detectVerificationChallenge(page.url(), bodyText);
      if (check.needed) {
        return { status: 'needs_verification', note: check.reason };
      }

      if (this.storageStatePath) {
        await context.storageState({ path: this.storageStatePath }).catch(() => {});
        await fs.chmod(this.storageStatePath, 0o600).catch(() => {});
      }

      await fillDistroKidUploadForm(page, release, { audioPath, coverPath });

      const submitBtn = page.locator(DISTROKID_SELECTORS.submit);
      if (!(await submitBtn.count())) {
        throw Object.assign(
          new Error('DistroKid upload form is missing the required submit button'),
          { code: 'missing_upload_control' }
        );
      }
      await Promise.all([
        page.waitForNavigation({ waitUntil: 'domcontentloaded', timeout: 120_000 }).catch(() => null),
        submitBtn.first().click(),
      ]);

      const postText = await page.evaluate(() => document.body?.innerText?.slice(0, 4000) || '');
      const postCheck = detectVerificationChallenge(page.url(), postText);
      if (postCheck.needed) {
        return { status: 'needs_verification', note: postCheck.reason };
      }

      const extracted = await page.evaluate(() => {
        const links = Array.from(document.querySelectorAll('a[href]')).map((a) => a.getAttribute('href') || '');
        const hyperfollow = links.find((h) => /hyperfollow\.com|distrokid\.com\/hyperfollow/i.test(h)) || '';
        const albumMatch = window.location.href.match(/albumuuid=([A-Za-z0-9_-]+)/i);
        return {
          album_uuid: albumMatch ? albumMatch[1] : '',
          hyperfollow_url: hyperfollow,
          distrokid_url: window.location.href,
        };
      });

      const albumUuid = String(extracted.album_uuid || '').trim();
      const hyperfollowUrl = sanitizeDistroKidUrl(extracted.hyperfollow_url);
      const distrokidUrl = sanitizeDistroKidUrl(extracted.distrokid_url);
      if (!isConfirmedDistroKidPublish({ album_uuid: albumUuid, hyperfollow_url: hyperfollowUrl, distrokid_url: distrokidUrl })) {
        throw Object.assign(
          new Error('DistroKid form submission did not produce a confirmed release identifier or redirect'),
          { code: 'unconfirmed_submit' }
        );
      }

      return {
        status: 'published',
        album_uuid: albumUuid,
        hyperfollow_url: hyperfollowUrl,
        distrokid_url: distrokidUrl,
      };
    } finally {
      await browser.close();
    }
  }
}

/**
 * Core single-job / daemon runner with dependency injection for unit testing.
 */
export class DistroKidWorker {
  constructor({ api, driver, assetFetcher = downloadReleaseAssets, secretsToScrub = [] }) {
    this.api = api;
    this.driver = driver;
    this.assetFetcher = assetFetcher;
    this.secretsToScrub = secretsToScrub.filter(Boolean);
  }

  async runOnce() {
    const job = await this.api.claim();
    if (!job) {
      return { idle: true };
    }

    const tmpDir = await fs.mkdtemp(path.join(os.tmpdir(), `aq-dk-${job.id}-`));
    try {
      const normalizedArtist = normalizeAllowedArtist(job.release?.artist_name);
      const normalizedRelease = { ...(job.release || {}), artist_name: normalizedArtist };
      const assets = await this.assetFetcher(normalizedRelease, tmpDir);
      const outcome = await this.driver.submitRelease({
        job,
        release: normalizedRelease,
        audioPath: assets.audioPath,
        coverPath: assets.coverPath,
      });

      if (outcome?.status === 'needs_verification') {
        const note = scrubSecrets(
          outcome.note || 'DistroKid requested 2FA/verification — complete verification and resume in Studio.',
          this.secretsToScrub
        );
        await this.api.reportStatus({
          job_id: job.id,
          claim_token: job.claim_token,
          status: 'needs_verification',
          verification_note: note,
        });
        return { idle: false, job_id: job.id, status: 'needs_verification', note };
      }

      if (outcome?.status === 'published') {
        const albumUuid = String(outcome.album_uuid || '').trim();
        const hyperfollowUrl = sanitizeDistroKidUrl(outcome.hyperfollow_url);
        const distrokidUrl = sanitizeDistroKidUrl(outcome.distrokid_url);
        if (!isConfirmedDistroKidPublish({ album_uuid: albumUuid, hyperfollow_url: hyperfollowUrl, distrokid_url: distrokidUrl })) {
          const errMsg = 'DistroKid submission did not confirm release publication';
          await this.api.reportStatus({
            job_id: job.id,
            claim_token: job.claim_token,
            status: 'failed',
            error_code: 'unconfirmed_submit',
            error_message: errMsg,
          });
          return { idle: false, job_id: job.id, status: 'failed', error_code: 'unconfirmed_submit', error_message: errMsg };
        }
        await this.api.reportStatus({
          job_id: job.id,
          claim_token: job.claim_token,
          status: 'published',
          album_uuid: albumUuid,
          hyperfollow_url: hyperfollowUrl,
          distrokid_url: distrokidUrl,
        });
        return {
          idle: false,
          job_id: job.id,
          status: 'published',
          album_uuid: albumUuid,
          hyperfollow_url: hyperfollowUrl,
          distrokid_url: distrokidUrl,
        };
      }

      const errCode = String(outcome?.error_code || 'unexpected_outcome');
      const errMsg = scrubSecrets(outcome?.error_message || 'Unexpected DistroKid driver outcome', this.secretsToScrub);
      await this.api.reportStatus({
        job_id: job.id,
        claim_token: job.claim_token,
        status: 'failed',
        error_code: errCode,
        error_message: errMsg,
      });
      return { idle: false, job_id: job.id, status: 'failed', error_code: errCode, error_message: errMsg };
    } catch (err) {
      const errCode = String(err?.code || 'worker_error');
      const errMsg = scrubSecrets(err?.message || String(err), this.secretsToScrub);
      await this.api.reportStatus({
        job_id: job.id,
        claim_token: job.claim_token,
        status: 'failed',
        error_code: errCode,
        error_message: errMsg,
      });
      return { idle: false, job_id: job.id, status: 'failed', error_code: errCode, error_message: errMsg };
    } finally {
      await fs.rm(tmpDir, { recursive: true, force: true }).catch(() => {});
    }
  }
}

async function main() {
  const once = process.argv.includes('--once');
  const siteUrl = process.env.AQ_SITE_URL || DEFAULT_SITE_URL;
  const workerToken = process.env.AQ_WORKER_TOKEN || '';
  const email = process.env.DISTROKID_EMAIL || '';
  const password = process.env.DISTROKID_PASSWORD || '';
  const storageStatePath = process.env.DISTROKID_STORAGE_STATE || '';
  const pollMs = Math.max(5_000, Number(process.env.DISTROKID_POLL_MS || DEFAULT_POLL_MS));
  const headless = process.env.DISTROKID_HEADLESS !== '0';

  const api = new ArtaQuestDistroKidApi({
    siteUrl,
    workerToken,
    workerId: process.env.DISTROKID_WORKER_ID,
  });
  const driver = new PlaywrightDistroKidDriver({ email, password, storageStatePath, headless });
  const worker = new DistroKidWorker({
    api,
    driver,
    secretsToScrub: [workerToken, password],
  });

  if (once) {
    const res = await worker.runOnce();
    console.log(JSON.stringify(res));
    return;
  }

  let stop = false;
  process.on('SIGINT', () => { stop = true; });
  process.on('SIGTERM', () => { stop = true; });

  while (!stop) {
    try {
      const res = await worker.runOnce();
      if (!res.idle) {
        console.log(JSON.stringify(res));
      }
    } catch (err) {
      console.error(scrubSecrets(err?.message || String(err), [workerToken, password]));
    }
    if (!stop) {
      await new Promise((r) => setTimeout(r, pollMs));
    }
  }
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
  main().catch((err) => {
    console.error(scrubSecrets(err?.message || String(err), [process.env.AQ_WORKER_TOKEN, process.env.DISTROKID_PASSWORD]));
    process.exit(1);
  });
}
