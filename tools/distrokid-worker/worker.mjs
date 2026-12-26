#!/usr/bin/env node
/**
 * DistroKid browser-automation worker for ArtaQuest (#378).
 *
 * Pulls queued `distrokid` music-release jobs from artaquest.com via the
 * authenticated worker API (`X-AQ-Worker`), submits them through DistroKid's
 * web upload flow using Playwright, and reports back the DistroKid album UUID,
 * HyperFollow URL, `needs_verification` pause state, or scrubbed error status.
 *
 * Security invariants:
 *   - Credentials (`AQ_WORKER_TOKEN`, `DISTROKID_EMAIL`, `DISTROKID_PASSWORD`)
 *     are read exclusively from environment variables (or local mode-600 env
 *     files managed outside the repo) — never hardcoded or logged.
 *   - 2FA / email verification / CAPTCHA challenges pause the job cleanly as
 *     `needs_verification` instead of retrying in a loop.
 *   - Downloaded audio/cover temp files are always removed in `finally`.
 */

import fs from 'node:fs/promises';
import os from 'node:os';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

export const DEFAULT_SITE_URL = 'https://artaquest.com';
export const DEFAULT_POLL_MS = 30_000;
export const DISTROKID_UPLOAD_URL = 'https://distrokid.com/new/';
export const DISTROKID_SIGNIN_URL = 'https://distrokid.com/signin/';

const VERIFICATION_URL_RE = /\/(twofactor|2fa|verify|verification|challenge|captcha|security-check)\b/i;
const VERIFICATION_TEXT_RE = /\b(two[- ]factor|2fa|verification code|security code|enter the code|check your email|confirm it['’]s you|captcha|human verification|one[- ]time code)\b/i;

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

/**
 * Download release audio and optional cover art into a temporary directory.
 */
export async function downloadReleaseAssets(release, tmpDir, fetchImpl = globalThis.fetch) {
  const audioUrl = String(release?.audio_url || '').trim();
  if (!audioUrl || !/^https?:\/\//i.test(audioUrl)) {
    throw Object.assign(new Error('Release is missing a valid audio_url'), { code: 'missing_audio' });
  }

  const audioExt = guessExt(audioUrl, release?.audio_mime, 'mp3');
  const audioPath = path.join(tmpDir, `track.${audioExt}`);
  const audioRes = await fetchImpl(audioUrl);
  if (!audioRes.ok) {
    throw Object.assign(new Error(`Audio download failed (HTTP ${audioRes.status})`), { code: 'audio_download_failed' });
  }
  const audioBuf = Buffer.from(await audioRes.arrayBuffer());
  if (audioBuf.length < 16) {
    throw Object.assign(new Error('Downloaded audio file is empty'), { code: 'empty_audio' });
  }
  await fs.writeFile(audioPath, audioBuf);

  let coverPath = null;
  const coverUrl = String(release?.cover_url || '').trim();
  if (coverUrl && /^https?:\/\//i.test(coverUrl)) {
    const coverRes = await fetchImpl(coverUrl);
    if (coverRes.ok) {
      const coverBuf = Buffer.from(await coverRes.arrayBuffer());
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
      }

      const artistSel = 'input[name="artistName"], #artistName';
      if (await page.locator(artistSel).count()) {
        await page.fill(artistSel, String(release.artist_name || 'ArtaQuest'));
      }
      const titleSel = 'input[name="title"], input[name="songTitle1"], #songTitle1';
      if (await page.locator(titleSel).count()) {
        await page.fill(titleSel, String(release.title || 'Untitled'));
      }
      const songwriterSel = 'input[name="songwriter1"], input[name="writer1"]';
      if (release.songwriter_credits && (await page.locator(songwriterSel).count())) {
        await page.fill(songwriterSel, String(release.songwriter_credits));
      }
      if (release.explicit) {
        const expSel = 'input[name="explicit1"][value="1"], input[name="explicit"][value="yes"]';
        if (await page.locator(expSel).count()) {
          await page.check(expSel);
        }
      }
      if (coverPath) {
        const coverInput = page.locator('input[type="file"][accept*="image"], #artwork');
        if (await coverInput.count()) {
          await coverInput.first().setInputFiles(coverPath);
        }
      }
      const audioInput = page.locator('input[type="file"][accept*="audio"], #audioFile1');
      if (await audioInput.count()) {
        await audioInput.first().setInputFiles(audioPath);
      }

      const submitBtn = page.locator('button[type="submit"], input[type="submit"], #doneButton');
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

      return {
        status: 'published',
        album_uuid: String(extracted.album_uuid || ''),
        hyperfollow_url: sanitizeDistroKidUrl(extracted.hyperfollow_url),
        distrokid_url: sanitizeDistroKidUrl(extracted.distrokid_url),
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
      const assets = await this.assetFetcher(job.release, tmpDir);
      const outcome = await this.driver.submitRelease({
        job,
        release: job.release,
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
