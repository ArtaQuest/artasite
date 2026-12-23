import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { describe, it } from "node:test";
import {
  AD_LABEL_MAX,
  PROFILE_AD_REL,
  isValidProfileAdUrl,
  resolveProfileAd,
  validateProfileAdDraft,
} from "./profile-ad.ts";

const SUPERPROF_URL =
  "https://www.superprof.ca/social-network-founder-and-ceo-teaches-you-influence-maximization-and-online-dating.html";

describe("Profile ad button helpers", () => {
  it("resolves a valid label and https/http URL", () => {
    assert.deepEqual(resolveProfileAd("Dating Coach", SUPERPROF_URL), {
      label: "Dating Coach",
      url: SUPERPROF_URL,
    });
    assert.deepEqual(resolveProfileAd("  My Site  ", "  http://example.com/offer  "), {
      label: "My Site",
      url: "http://example.com/offer",
    });
  });

  it("caps labels at AD_LABEL_MAX characters", () => {
    const long = "A".repeat(AD_LABEL_MAX + 15);
    const resolved = resolveProfileAd(long, "https://example.com");
    assert.ok(resolved);
    assert.equal(resolved.label.length, AD_LABEL_MAX);
  });

  it("returns null when either label or URL is missing or invalid", () => {
    assert.equal(resolveProfileAd("", SUPERPROF_URL), null);
    assert.equal(resolveProfileAd("Dating Coach", ""), null);
    assert.equal(resolveProfileAd(null, undefined), null);
    for (const bad of [
      "javascript:alert(1)",
      "JAVASCRIPT:alert(1)",
      "data:text/html,<script>alert(1)</script>",
      "ftp://example.com/file",
      "mailto:founder@artaquest.com",
      "//evil.example.com/phish",
      "example.com/no-scheme",
      "https://",
      "https://example.com/has space",
    ]) {
      assert.equal(isValidProfileAdUrl(bad), false, `expected invalid URL: ${bad}`);
      assert.equal(resolveProfileAd("Offer", bad), null, `expected null for URL: ${bad}`);
    }
  });

  it("validates settings form drafts (both blank, both valid, half-filled, bad scheme)", () => {
    assert.equal(validateProfileAdDraft("", ""), null);
    assert.equal(validateProfileAdDraft("   ", "   "), null);
    assert.equal(validateProfileAdDraft("Dating Coach", SUPERPROF_URL), null);
    assert.ok(validateProfileAdDraft("Dating Coach", ""));
    assert.ok(validateProfileAdDraft("", SUPERPROF_URL));
    assert.ok(validateProfileAdDraft("Evil", "javascript:alert(1)"));
  });

  it("wires Profile.tsx and Account.tsx with sponsored new-tab link and mobile-safe truncation", () => {
    assert.equal(PROFILE_AD_REL, "noopener noreferrer sponsored");
    const profileSrc = readFileSync(new URL("./Profile.tsx", import.meta.url), "utf8");
    assert.equal(profileSrc.includes("resolveProfileAd"), true);
    assert.equal(profileSrc.includes("PROFILE_AD_REL"), true);
    assert.match(profileSrc, /target="_blank"[\s\S]{0,120}rel=\{PROFILE_AD_REL\}/);
    assert.match(profileSrc, /max-w-full[\s\S]{0,250}truncate/);

    const accountSrc = readFileSync(new URL("./Account.tsx", import.meta.url), "utf8");
    assert.equal(accountSrc.includes("validateProfileAdDraft"), true);
    assert.equal(accountSrc.includes("AD_LABEL_MAX"), true);
    assert.equal(accountSrc.includes("adLabel"), true);
    assert.equal(accountSrc.includes("adUrl"), true);
  });
});
