#!/usr/bin/env node
/**
 * Real headless Chromium (Playwright) verification of:
 *   1. Sign-Up flow (unique +e2e alias -> 6-digit OTP -> Identity/DOB step)
 *   2. Persistent session across reload
 *   3. Sign-Out -> Sign-In flow (same alias -> 6-digit OTP -> authenticated state)
 *
 * All secrets/tokens are read strictly from env vars and sent via headers (never URLs or logs).
 */
import { chromium } from "playwright";

const BASE_URL = (process.env.ARTAQUEST_SITE_URL || "https://artaquest.com").replace(/\/$/, "");
const PORTAL_PATH = (process.env.ARTAQUEST_PORTAL_PATH || "/artacast/portal/").replace(/\/?$/, "/");
const TEST_EMAIL = (process.env.E2E_AUTH_EMAIL || "").trim();
const OTP_FETCH_URL = (process.env.E2E_OTP_FETCH_URL || "").trim();
const OTP_FETCH_TOKEN = (process.env.E2E_OTP_FETCH_TOKEN || "").trim();

function makeUniqueAlias(email) {
  const at = email.indexOf("@");
  if (at <= 0) throw new Error("E2E_AUTH_EMAIL must be a valid email address");
  const local = email.slice(0, at).split("+")[0];
  const domain = email.slice(at + 1);
  return `${local}+e2e${Date.now()}@${domain}`;
}

async function fetchLatestOtp(email, sinceEpochMs) {
  if (!OTP_FETCH_URL) {
    throw new Error("E2E_OTP_FETCH_URL env var is required to fetch 6-digit email OTPs");
  }
  const deadline = Date.now() + 60_000;
  while (Date.now() < deadline) {
    try {
      const url = `${OTP_FETCH_URL}?email=${encodeURIComponent(email)}&since=${sinceEpochMs}`;
      const res = await fetch(url, {
        headers: OTP_FETCH_TOKEN ? { Authorization: `Bearer ${OTP_FETCH_TOKEN}` } : {},
      });
      if (res.ok) {
        const data = await res.json();
        if (data.code && /^\d{6}$/.test(String(data.code))) {
          return String(data.code);
        }
      }
    } catch {
      // Transient fetch error — retry until deadline
    }
    await new Promise((r) => setTimeout(r, 2500));
  }
  throw new Error("Timed out waiting for 6-digit OTP");
}

async function enterOtpAndSubmit(page, code) {
  const inputs = page.locator('input[inputmode="numeric"], input[autocomplete="one-time-code"]');
  await inputs.first().waitFor({ state: "visible", timeout: 15_000 });
  const count = await inputs.count();
  if (count >= 6) {
    for (let i = 0; i < 6; i++) {
      await inputs.nth(i).fill(code[i]);
    }
  } else {
    await inputs.first().fill(code);
  }
  // Allow auto-submit on 6th digit to fire without racing a detached button click
  await page.waitForTimeout(800);
  const verifyBtn = page.getByRole("button", { name: /verify|sign in/i }).first();
  if ((await verifyBtn.isVisible().catch(() => false)) && (await verifyBtn.isEnabled().catch(() => false))) {
    await verifyBtn.click();
  }
}

async function fillDobIfPresent(page) {
  const day = page.getByLabel("Birth day").first();
  const month = page.getByLabel("Birth month").first();
  const year = page.getByLabel("Birth year").first();

  if (await day.isVisible({ timeout: 2_000 }).catch(() => false)) {
    const tag = await day.evaluate((el) => el.tagName.toLowerCase());
    if (tag === "select") {
      await day.selectOption("15");
      await month.selectOption("05").catch(() => month.selectOption("5"));
      await year.selectOption("2000");
    } else {
      await day.fill("15");
      await month.fill("05");
      await year.fill("2000");
    }
  }
}

async function run() {
  if (!TEST_EMAIL) {
    throw new Error("E2E_AUTH_EMAIL env var is required");
  }
  const runEmail = makeUniqueAlias(TEST_EMAIL);
  const browser = await chromium.launch({ headless: true });
  const context = await browser.newContext({ viewport: { width: 1280, height: 800 } });
  const page = await context.newPage();
  const steps = {};

  try {
    // ── 1. Sign-Up (Unique Alias -> OTP -> Identity + DOB Step) ───────────────
    const t0 = Date.now();
    await page.goto(`${BASE_URL}${PORTAL_PATH}`, { waitUntil: "networkidle" });
    await page.getByRole("button", { name: /sign in|apply|create/i }).first().click();

    const emailInput = page.locator('input[type="email"]').first();
    await emailInput.waitFor({ state: "visible", timeout: 15_000 });
    await emailInput.fill(runEmail);
    await page.getByRole("button", { name: /continue|send.*code/i }).first().click();

    const otp1 = await fetchLatestOtp(runEmail, t0);
    await enterOtpAndSubmit(page, otp1);

    // Identity step (must appear on fresh +alias sign-up)
    const displayNameInput = page.getByLabel(/display name/i).first();
    await displayNameInput.waitFor({ state: "visible", timeout: 15_000 });
    await displayNameInput.fill("E2E Test Student");
    await fillDobIfPresent(page);

    const continueBtn = page.getByRole("button", { name: /finish setup|continue/i }).first();
    await continueBtn.waitFor({ state: "visible", timeout: 10_000 });
    await continueBtn.click();
    steps.identity_step = "completed";

    await page.waitForLoadState("networkidle");
    steps.signup_ok = true;

    // ── 2. Persistent session across reload ───────────────────────────────────
    await page.reload({ waitUntil: "networkidle" });
    const signOutBtn = page
      .getByRole("button", { name: /sign out/i })
      .or(page.getByRole("link", { name: /sign out/i }));
    await signOutBtn.first().waitFor({ state: "visible", timeout: 15_000 });
    steps.session_persisted = true;

    // ── 3. Sign-Out & Sign-In ─────────────────────────────────────────────────
    await signOutBtn.first().click();
    await page.waitForLoadState("networkidle");

    const t1 = Date.now();
    await page
      .getByRole("button", { name: /sign in/i })
      .or(page.getByRole("link", { name: /sign in/i }))
      .first()
      .click();
    await page.locator('input[type="email"]').first().fill(runEmail);
    await page.getByRole("button", { name: /send.*code|continue/i }).first().click();

    const otp2 = await fetchLatestOtp(runEmail, t1);
    await enterOtpAndSubmit(page, otp2);
    await signOutBtn.first().waitFor({ state: "visible", timeout: 15_000 });
    steps.signin_ok = true;

    console.log(JSON.stringify({ pass: true, steps }));
  } catch (err) {
    console.log(JSON.stringify({ pass: false, steps, error: String(err?.message || err) }));
    process.exitCode = 1;
  } finally {
    await browser.close();
  }
}

run();

