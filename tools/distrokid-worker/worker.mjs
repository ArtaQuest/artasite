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
 *   - Both DistroKid AI-generated disclosure flags (artwork + song) MUST be
 *     located and explicitly set to Yes before submission; missing or unset
 *     controls fail closed so a release is never submitted without disclosure.
 *   - Two-account artist allowlist: only `ArtaQuest` (default; legacy
 *     `ArtaSong`/`ArtaMusic` map to `ArtaQuest`) or `ArtaCEO` are permitted.
 *   - Mandatory agreement checkboxes are checked automatically while disabled
 *     checkboxes, non-mandatory checkboxes, paid Album Extras, and Mixea
 *     upsells are strictly excluded.
 *   - 2FA / email verification / CAPTCHA challenges pause the job cleanly as
 *     `needs_verification` instead of retrying in a loop.
 *   - Downloaded audio/cover temp files are always removed in `finally`,
 *     restricted to HTTPS (or configured site origin) with strict size caps.
 *   - Playwright storageState files are chmod 0600 on disk.
 *
 * Fail-closed compliance error codes:
 *   - `invalid_artist_name` — artist is outside the `ArtaQuest` / `ArtaCEO` allowlist.
 *   - `artist_select_failed` — `<select>` artist dropdown lacks the allowed artist.
 *   - `missing_artist_control` — upload form lacks an artist `<select>` or `<input>` control.
 *   - `missing_ai_artwork_flag` — artwork AI disclosure question could not be located or verified Yes.
 *   - `missing_ai_song_flag` — song AI disclosure question could not be located or verified Yes.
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
export const LEGACY_ARTIST_ALIASES = Object.freeze({
  artasong: 'ArtaQuest',
  artamusic: 'ArtaQuest',
});

export const AI_DISCLOSURE_QUESTIONS = Object.freeze({
  artwork: Object.freeze({
    key: 'artwork',
    label: 'Does this artwork contain mostly AI-generated content?',
    pattern: /does\s+this\s+artwork\s+contain\s+mostly\s+ai[- ]generated\s+content/i,
    errorCode: 'missing_ai_artwork_flag',
  }),
  song: Object.freeze({
    key: 'song',
    label: 'Does this song include AI-generated music, vocals, or lyrics?',
    pattern: /does\s+this\s+song\s+include\s+ai[- ]generated\s+music,?\s*vocals,?\s*or\s+lyrics/i,
    errorCode: 'missing_ai_song_flag',
  }),
});

export const PAID_EXTRA_RE =
  /\b(mixea|mastering|store maximizer|leave a legacy|social media pack|youtube content id|content id|shazam|discovery pack|loudness normali[sz]ation|dolby atmos|wheel of playlist|tidal master|apple digital master|album extras?|paid extras?|optional extras?|upsell|add[- ]on|upgrade)\b|\$\s*\d+(?:\.\d{2})?|\bper\s+year\b|\/\s*yr\b|\bone[- ]time\b/i;

export const MANDATORY_AGREEMENT_RE =
  /(?:\b(?<!\b(?:non|not)[\s-])(?:mandatory|agreement|distribution agreement|terms of|i have read|i agree|i understand|i confirm|i recorded this music|authorized to sell|collect all royalties|not using any other artist|selected youtube music|won['’]t email distrokid|acknowledge|certify|important checkbox|legal (?:terms|agreement|notice))\b|(?:^|[\s_-])(?<!(?:^|[\s_-])(?:non|not)[\s_-])(?:agree|agreement|confirm|terms|mandatory|mandatorycheckbox|tos)(?=$|[\s_-]))/i;

export const DISTROKID_SELECTORS = {
  artistSelect:
    'select[name="artistName"], select#artistName, select[name="artist"], select[name="bandName"], select#bandName, #artistSelect, #bandNameSelect',
  artist: 'input[name="artistName"], input#artistName, input[name="bandName"], input#bandName',
  title: 'input[name="title"], input[name="songTitle1"], #songTitle1',
  language: 'select[name="language"], #language, select[name="albumLanguage"]',
  genre: 'select[name="genrePrimary"], #genrePrimary, select[name="genre"], #genre',
  songwriter: 'input[name="songwriter1"], input[name="writer1"]',
  explicit: 'input[name="explicit1"][value="1"], input[name="explicit"][value="yes"]',
  cover: 'input[type="file"][accept*="image"], #artwork',
  audio: 'input[type="file"][accept*="audio"], #audioFile1',
  aiArtworkYes:
    'input[type="radio"][name*="ai" i][name*="art" i][value="1"], input[type="radio"][name*="ai" i][name*="art" i][value="yes" i], input[type="radio"][name*="artwork" i][name*="ai" i][value="1"], input[type="radio"][name*="artwork" i][name*="ai" i][value="yes" i], #aiArtworkYes, #artworkAiYes',
  aiSongYes:
    'input[type="radio"][name*="ai" i][name*="song" i][value="1"], input[type="radio"][name*="ai" i][name*="song" i][value="yes" i], input[type="radio"][name*="ai" i][name*="track" i][value="1"], input[type="radio"][name*="ai" i][name*="track" i][value="yes" i], input[type="radio"][name*="aiGenerated" i][value="1"], input[type="radio"][name*="aiGenerated" i][value="yes" i], #aiSongYes, #songAiYes',
  agreements:
    'input[type="checkbox"][name^="chkbox"], input[type="checkbox"][name*="confirm" i], input[type="checkbox"][name*="agree" i], input[type="checkbox"][name*="mandatory" i], input[type="checkbox"][data-mandatory="true"], input[type="checkbox"].mandatoryCheckbox, .mandatoryCheckboxes input[type="checkbox"]',
  submit: 'button[type="submit"], input[type="submit"], #doneButton',
};

const VERIFICATION_URL_RE = /\/(twofactor|2fa|verify|verification|challenge|captcha|security-check)\b/i;
const VERIFICATION_TEXT_RE = /\b(two[- ]factor|2fa|verification code|security code|enter the code|check your email|confirm it['’]s you|captcha|human verification|one[- ]time code)\b/i;
const UNCONFIRMED_DK_PATH_RE = /^\/(new|signin)(\/|$)/i;

/**
 * Enforce the two-account DistroKid brand allowlist:
 *   - Empty/missing defaults to `ArtaQuest` (company AI releases).
 *   - Legacy `ArtaSong` / `ArtaMusic` normalize to `ArtaQuest`.
 *   - `ArtaQuest` and `ArtaCEO` are accepted (case-insensitive, canonical casing returned).
 *   - Any other artist name is rejected with `code: 'invalid_artist_name'`.
 */
export function normalizeAllowedArtist(raw) {
  const trimmed = String(raw ?? '').trim();
  if (!trimmed) {
    return 'ArtaQuest';
  }
  const key = trimmed.toLowerCase();
  if (Object.prototype.hasOwnProperty.call(LEGACY_ARTIST_ALIASES, key)) {
    return LEGACY_ARTIST_ALIASES[key];
  }
  const exact = ALLOWED_ARTISTS.find((a) => a.toLowerCase() === key);
  if (exact) {
    return exact;
  }
  throw Object.assign(
    new Error(`Artist "${trimmed}" is not in the DistroKid allowlist (allowed: ${ALLOWED_ARTISTS.join(', ')})`),
    { code: 'invalid_artist_name' }
  );
}

/**
 * Detect whether checkbox metadata belongs to a paid Album Extra or Mixea upsell.
 */
export function isPaidExtraCheckbox({
  name = '',
  id = '',
  className = '',
  ancestorHint = '',
  labelText = '',
  label = '',
  sectionText = '',
} = {}) {
  const combined = `${name} ${id} ${className} ${ancestorHint} ${labelText} ${label} ${sectionText}`.trim();
  return Boolean(combined && PAID_EXTRA_RE.test(combined));
}

/**
 * Classify whether a checkbox on DistroKid's upload form is a mandatory
 * confirmation/agreement checkbox that must be checked before submit.
 * Paid Album Extras and Mixea upsells are always rejected (including via
 * `ancestorHint` and bounded `sectionText`), while mandatory matching only
 * inspects checkbox attributes and label text (never broad `sectionText`).
 */
export function isMandatoryAgreementCheckbox(meta = {}) {
  if (!meta || typeof meta !== 'object') return false;
  if (isPaidExtraCheckbox(meta)) {
    return false;
  }
  if (meta.required === true) {
    return true;
  }
  const own = `${meta.name || ''} ${meta.id || ''} ${meta.className || ''} ${meta.labelText || ''} ${meta.label || ''}`.trim();
  if (!own) return false;
  return MANDATORY_AGREEMENT_RE.test(own);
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
      try {
        await page.selectOption(selector, { value });
        return true;
      } catch {
        return false;
      }
    }
  }
  return false;
}

/**
 * Set the DistroKid artist field using either the `<select>` artist dropdown or
 * text `<input>`, strictly enforcing `normalizeAllowedArtist()`.
 * Fails closed if the `<select>` dropdown lacks the allowed artist (`artist_select_failed`),
 * never calls `page.fill()` on a `<select>`, and fails closed if no artist control exists
 * (`missing_artist_control`).
 */
async function setArtistField(page, rawArtistName) {
  const artistName = normalizeAllowedArtist(rawArtistName);

  if (await page.locator(DISTROKID_SELECTORS.artistSelect).count()) {
    const selected = await selectDropdownOption(page, DISTROKID_SELECTORS.artistSelect, artistName);
    if (!selected) {
      throw Object.assign(
        new Error(`Could not select allowed artist "${artistName}" in DistroKid artist dropdown`),
        { code: 'artist_select_failed' }
      );
    }
    return artistName;
  }

  const artistLoc = page.locator(DISTROKID_SELECTORS.artist);
  if (await artistLoc.count()) {
    const firstArtist = typeof artistLoc.first === 'function' ? artistLoc.first() : artistLoc;
    const tag =
      typeof firstArtist.evaluate === 'function'
        ? await firstArtist.evaluate((el) => String(el?.tagName || '').toLowerCase()).catch(() => '')
        : '';
    if (tag === 'select') {
      const selected = await selectDropdownOption(page, DISTROKID_SELECTORS.artist, artistName);
      if (!selected) {
        throw Object.assign(
          new Error(`Could not select allowed artist "${artistName}" in DistroKid artist dropdown`),
          { code: 'artist_select_failed' }
        );
      }
      return artistName;
    }
    await page.fill(DISTROKID_SELECTORS.artist, artistName);
    return artistName;
  }

  throw Object.assign(
    new Error('DistroKid upload form is missing the required artist select/input control'),
    { code: 'missing_artist_control' }
  );
}

/**
 * Locate and explicitly set one DistroKid AI-generated disclosure question
 * ('artwork' or 'song') to Yes. Fails closed if the control cannot be found
 * or verified as Yes.
 */
export async function setAiDisclosureYes(page, kind) {
  const q = AI_DISCLOSURE_QUESTIONS[kind];
  if (!q) {
    throw Object.assign(new Error(`Unknown AI disclosure question: ${kind}`), { code: 'invalid_ai_question' });
  }
  const selector = kind === 'artwork' ? DISTROKID_SELECTORS.aiArtworkYes : DISTROKID_SELECTORS.aiSongYes;

  // Strategy A: direct radio selector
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
        new Error(`Unable to interact with AI disclosure control for "${q.label}"`),
        { code: q.errorCode }
      );
    }
    if (typeof first.isChecked === 'function') {
      const checked = await first.isChecked();
      if (!checked) {
        throw Object.assign(
          new Error(`AI disclosure flag could not be verified as Yes: "${q.label}"`),
          { code: q.errorCode }
        );
      }
    }
    return { ok: true, method: 'selector' };
  }

  // Strategy B: DOM text/label discovery for resilient matching on DistroKid's live form
  if (typeof page.evaluate === 'function') {
    const otherQ = AI_DISCLOSURE_QUESTIONS[kind === 'artwork' ? 'song' : 'artwork'];
    const domResult = await page
      .evaluate(
        ({ patternSource, patternFlags, otherPatternSource, otherPatternFlags }) => {
          if (typeof document === 'undefined' || !document.querySelectorAll) {
            return { ok: false };
          }
          const qRe = new RegExp(patternSource, patternFlags);
          const otherRe = new RegExp(otherPatternSource, otherPatternFlags);
          const yesTextRe = /^\s*yes\b/i;
          const yesValRe = /^(1|yes|true)$/i;

          const escapeAttr = (val) =>
            typeof CSS !== 'undefined' && typeof CSS.escape === 'function'
              ? CSS.escape(val)
              : String(val).replace(/["\\]/g, '\\$&');

          const getLabelText = (el) => {
            const wrapping = el.closest ? el.closest('label') : null;
            if (wrapping) return String(wrapping.innerText || wrapping.textContent || '').trim();
            if (el.id) {
              const lbl = document.querySelector(`label[for="${escapeAttr(el.id)}"]`);
              if (lbl) return String(lbl.innerText || lbl.textContent || '').trim();
            }
            const next = el.nextElementSibling || el.nextSibling;
            if (next) return String(next.innerText || next.textContent || '').trim();
            return '';
          };

          const candidates = Array.from(document.querySelectorAll('fieldset, section, div, tr, li'))
            .filter((el) => {
              if (String(el.tagName || '').toUpperCase() === 'FORM') return false;
              const txt = String(el.innerText || el.textContent || '');
              if (!qRe.test(txt) || otherRe.test(txt)) return false;
              return Boolean(el.querySelector('input[type="radio"], select'));
            })
            .sort(
              (a, b) =>
                String(a.innerText || a.textContent || '').length - String(b.innerText || b.textContent || '').length
            );

          for (const container of candidates) {
            const allRadios = Array.from(container.querySelectorAll('input[type="radio"]'));
            const allSelects = Array.from(container.querySelectorAll('select'));

            // Require an unambiguous single-control container (at most one radio group OR one select)
            if (allRadios.length > 0 && allSelects.length > 0) {
              continue;
            }

            if (allRadios.length > 0) {
              const radioGroups = new Set(allRadios.map((r) => String(r.name || '').trim()));
              if (radioGroups.size > 1 || (radioGroups.has('') && allRadios.length > 2)) {
                continue;
              }
              const radios = allRadios.filter((r) => !r.disabled);
              for (const radio of radios) {
                const lbl = getLabelText(radio);
                const val = String(radio.value || '').trim();
                if (yesTextRe.test(lbl) || yesValRe.test(val)) {
                  if (typeof radio.click === 'function') {
                    radio.click();
                  }
                  if (!radio.checked) {
                    radio.checked = true;
                    radio.dispatchEvent?.(new Event('input', { bubbles: true }));
                    radio.dispatchEvent?.(new Event('change', { bubbles: true }));
                  }
                  if (radio.checked) {
                    return { ok: true, method: 'dom_radio' };
                  }
                }
              }
            } else if (allSelects.length === 1) {
              const sel = allSelects[0];
              if (!sel.disabled) {
                const opts = Array.from(sel.options || []);
                const yesOpt = opts.find(
                  (o) => yesTextRe.test(String(o.text || '')) || yesValRe.test(String(o.value || '').trim())
                );
                if (yesOpt) {
                  sel.value = yesOpt.value;
                  sel.dispatchEvent?.(new Event('input', { bubbles: true }));
                  sel.dispatchEvent?.(new Event('change', { bubbles: true }));
                  if (sel.value === yesOpt.value) {
                    return { ok: true, method: 'dom_select' };
                  }
                }
              }
            }
          }
          return { ok: false };
        },
        {
          patternSource: q.pattern.source,
          patternFlags: q.pattern.flags,
          otherPatternSource: otherQ.pattern.source,
          otherPatternFlags: otherQ.pattern.flags,
        }
      )
      .catch(() => ({ ok: false }));

    if (domResult?.ok) {
      return domResult;
    }
  }

  throw Object.assign(
    new Error(`Could not locate and set required AI disclosure flag to Yes: "${q.label}"`),
    { code: q.errorCode }
  );
}

/**
 * Enforce BOTH mandatory DistroKid AI disclosure flags (artwork + song) to Yes.
 */
export async function setAiDisclosureFlags(page) {
  const artwork = await setAiDisclosureYes(page, 'artwork');
  const song = await setAiDisclosureYes(page, 'song');
  return { artwork, song };
}

/**
 * Check all mandatory DistroKid confirmation/agreement checkboxes before submit,
 * while strictly skipping disabled checkboxes, non-mandatory checkboxes, paid
 * Album Extras, and Mixea upsells.
 * Fails closed (`missing_agreement_checkboxes`) if no mandatory agreement checkboxes
 * can be located and verified as checked.
 */
export async function checkMandatoryAgreements(page) {
  if (typeof page.evaluate === 'function') {
    const domRes = await page
      .evaluate(
        ({ paidSource, paidFlags, mandatorySource, mandatoryFlags }) => {
          if (typeof document === 'undefined' || !document.querySelectorAll) {
            return null;
          }
          const paidRe = new RegExp(paidSource, paidFlags);
          const mandatoryRe = new RegExp(mandatorySource, mandatoryFlags);

          const escapeAttr = (val) =>
            typeof CSS !== 'undefined' && typeof CSS.escape === 'function'
              ? CSS.escape(val)
              : String(val).replace(/["\\]/g, '\\$&');

          const getLabelText = (cb) => {
            const wrapping = cb.closest ? cb.closest('label') : null;
            if (wrapping) return String(wrapping.innerText || wrapping.textContent || '').trim();
            if (cb.id) {
              const lbl = document.querySelector(`label[for="${escapeAttr(cb.id)}"]`);
              if (lbl) return String(lbl.innerText || lbl.textContent || '').trim();
            }
            const parent = cb.parentElement;
            if (parent) return String(parent.innerText || parent.textContent || '').trim().slice(0, 300);
            return '';
          };

          const getSectionText = (cb) => {
            if (typeof cb.closest === 'function') {
              let container = cb.closest('fieldset, section, tr, li, div');
              for (let depth = 0; depth < 3 && container; depth += 1) {
                const tag = String(container.tagName || '').toLowerCase();
                if (tag === 'form' || tag === 'body' || tag === 'html') break;
                const txt = String(container.innerText || container.textContent || '').trim();
                if (txt.length >= 15) {
                  return txt.slice(0, 500);
                }
                container = container.parentElement;
              }
            }
            if (cb.parentElement) {
              return String(cb.parentElement.innerText || cb.parentElement.textContent || '').trim().slice(0, 500);
            }
            return '';
          };

          const boxes = Array.from(document.querySelectorAll('input[type="checkbox"]')).filter((cb) => !cb.disabled);
          let checkedCount = 0;
          let failedCount = 0;
          let skippedPaidCount = 0;

          for (const cb of boxes) {
            const extraAncestor = cb.closest?.('[class*="extra" i], [id*="extra" i], [class*="mixea" i], [id*="mixea" i]');
            const ancestorHint = extraAncestor
              ? `${extraAncestor.className || ''} ${extraAncestor.id || ''}`
              : '';
            const labelText = getLabelText(cb);
            const sectionText = getSectionText(cb);
            const own = `${cb.name || ''} ${cb.id || ''} ${cb.className || ''} ${labelText}`.trim();
            const paidHay = `${own} ${ancestorHint} ${sectionText}`.trim();
            if (!paidHay) continue;

            if (paidRe.test(paidHay)) {
              skippedPaidCount += 1;
              continue;
            }
            const isRequired = Boolean(cb.required || cb.getAttribute?.('aria-required') === 'true');
            if (!isRequired && (!own || !mandatoryRe.test(own))) {
              continue;
            }
            if (!cb.checked) {
              if (typeof cb.click === 'function') {
                cb.click();
              }
              if (!cb.checked) {
                cb.checked = true;
                cb.dispatchEvent?.(new Event('input', { bubbles: true }));
                cb.dispatchEvent?.(new Event('change', { bubbles: true }));
              }
            }
            if (cb.checked) {
              checkedCount += 1;
            } else {
              failedCount += 1;
            }
          }
          return { checkedCount, failedCount, skippedPaidCount };
        },
        {
          paidSource: PAID_EXTRA_RE.source,
          paidFlags: PAID_EXTRA_RE.flags,
          mandatorySource: MANDATORY_AGREEMENT_RE.source,
          mandatoryFlags: MANDATORY_AGREEMENT_RE.flags,
        }
      )
      .catch(() => null);

    // If DOM scanning ran on a live document, never fall through to the locator loop.
    if (domRes !== null) {
      if (domRes.failedCount > 0) {
        throw Object.assign(
          new Error('One or more mandatory DistroKid agreement checkboxes failed to stay checked'),
          { code: 'missing_agreement_checkboxes' }
        );
      }
      if (domRes.checkedCount > 0) {
        return { checkedCount: domRes.checkedCount, skippedPaidExtras: domRes.skippedPaidCount };
      }
      throw Object.assign(
        new Error('Could not locate and check required DistroKid agreement checkboxes before submit'),
        { code: 'missing_agreement_checkboxes' }
      );
    }
  }

  const loc = page.locator(DISTROKID_SELECTORS.agreements);
  const count = await loc.count();
  if (count > 0) {
    let checkedCount = 0;
    let skippedPaidExtras = 0;
    for (let i = 0; i < count; i += 1) {
      const item =
        typeof loc.nth === 'function' ? loc.nth(i) : typeof loc.first === 'function' ? loc.first() : loc;

      if (typeof item.isDisabled === 'function' && (await item.isDisabled())) {
        continue;
      }

      let meta = null;
      let evaluateFailed = false;
      if (typeof item.evaluate === 'function') {
        try {
          meta = await item.evaluate((cb) => {
            if (!cb || typeof cb !== 'object') return null;
            if (
              !('name' in cb) &&
              !('id' in cb) &&
              !('type' in cb) &&
              !('className' in cb) &&
              !('label' in cb) &&
              !('labelText' in cb) &&
              !('disabled' in cb) &&
              !('required' in cb) &&
              !('sectionText' in cb)
            ) {
              return null;
            }
            const escapeAttr = (val) =>
              typeof CSS !== 'undefined' && typeof CSS.escape === 'function'
                ? CSS.escape(val)
                : String(val).replace(/["\\]/g, '\\$&');

            const extraAncestor = cb.closest?.('[class*="extra" i], [id*="extra" i], [class*="mixea" i], [id*="mixea" i]');
            const ancestorHint = extraAncestor
              ? `${extraAncestor.className || ''} ${extraAncestor.id || ''}`
              : '';

            let labelText = String(cb.labelText || cb.label || '').trim();
            if (!labelText) {
              const wrapping = cb.closest ? cb.closest('label') : null;
              if (wrapping) {
                labelText = String(wrapping.innerText || wrapping.textContent || '').trim();
              }
            }
            if (!labelText && cb.id && typeof document !== 'undefined' && document.querySelector) {
              const lbl = document.querySelector(`label[for="${escapeAttr(cb.id)}"]`);
              if (lbl) labelText = String(lbl.innerText || lbl.textContent || '').trim();
            }
            if (!labelText && cb.parentElement) {
              labelText = String(cb.parentElement.innerText || cb.parentElement.textContent || '').trim().slice(0, 300);
            }

            let sectionText = String(cb.sectionText || '');
            if (!sectionText && typeof cb.closest === 'function') {
              let container = cb.closest('fieldset, section, tr, li, div');
              for (let depth = 0; depth < 3 && container; depth += 1) {
                const tag = String(container.tagName || '').toLowerCase();
                if (tag === 'form' || tag === 'body' || tag === 'html') break;
                const txt = String(container.innerText || container.textContent || '').trim();
                if (txt.length >= 15) {
                  sectionText = txt.slice(0, 500);
                  break;
                }
                container = container.parentElement;
              }
            }
            if (!sectionText && cb.parentElement) {
              sectionText = String(cb.parentElement.innerText || cb.parentElement.textContent || '').trim().slice(0, 500);
            }

            return {
              disabled: Boolean(cb.disabled),
              name: String(cb.name || ''),
              id: String(cb.id || ''),
              className: String(cb.className || ''),
              ancestorHint,
              labelText,
              sectionText,
              required: Boolean(cb.required || cb.getAttribute?.('aria-required') === 'true'),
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

      if (typeof item.check === 'function') {
        await item.check();
      } else if (typeof page.check === 'function') {
        await page.check(DISTROKID_SELECTORS.agreements);
      } else if (typeof item.click === 'function') {
        await item.click();
      }
      if (typeof item.isChecked === 'function' && !(await item.isChecked())) {
        throw Object.assign(
          new Error('Mandatory DistroKid agreement checkbox could not be verified as checked'),
          { code: 'missing_agreement_checkboxes' }
        );
      }
      checkedCount += 1;
    }
    if (checkedCount > 0) {
      return { checkedCount, skippedPaidExtras };
    }
  }

  throw Object.assign(
    new Error('Could not locate and check required DistroKid agreement checkboxes before submit'),
    { code: 'missing_agreement_checkboxes' }
  );
}

/**
 * Populate DistroKid's `/new/` upload form fields from release metadata, including
 * allowlisted `artist_name` (`<select>` or `<input>`), `title`, `language`, primary
 * `genre`, songwriter credits, explicit flag, optional cover artwork, required audio
 * file, BOTH fail-closed AI-generated disclosure flags, and mandatory agreement checkboxes.
 */
export async function fillDistroKidUploadForm(page, release, { audioPath = '', coverPath = null } = {}) {
  const artistName = await setArtistField(page, release?.artist_name);
  const title = String(release?.title || '').trim() || 'Untitled';
  const language = String(release?.language || '').trim() || 'English';
  const genre = String(release?.genre || '').trim() || 'Electronic';
  const songwriterCredits = String(release?.songwriter_credits || '').trim();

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
  return { artistName };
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
      const canonicalArtist = normalizeAllowedArtist(job.release?.artist_name);
      const normalizedRelease = { ...(job.release || {}), artist_name: canonicalArtist };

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
