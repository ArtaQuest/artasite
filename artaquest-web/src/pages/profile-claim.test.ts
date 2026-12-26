import { describe, it } from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { fileURLToPath } from "node:url";
import { dirname, resolve } from "node:path";
import {
  IG_AUTH_START_PATH,
  buildInstagramAuthUrl,
  buildProfilePath,
  canRenderClaimOnboarding,
  canSubmitClaimDelete,
  isUnclaimedProfile,
  normalizeFollowRecommendations,
  normalizeProfileClaimMeta,
  parseClaimCallback,
  safeClaimRedirect,
  validateClaimDob,
} from "./profile-claim.ts";

const HERE = dirname(fileURLToPath(import.meta.url));
const PROFILE_SRC = readFileSync(resolve(HERE, "Profile.tsx"), "utf8");
const LOGIN_SRC = readFileSync(resolve(HERE, "Login.tsx"), "utf8");
const ONBOARDING_SRC = readFileSync(resolve(HERE, "../components/ClaimOnboarding.tsx"), "utf8");
const AUTH_SRC = readFileSync(resolve(HERE, "../lib/auth.ts"), "utf8");

describe("unclaimed profile metadata & claim URLs", () => {
  it("normalizes claim_status, ig_handle, and ig_url defensively", () => {
    assert.deepEqual(
      normalizeProfileClaimMeta({
        claim_status: "unclaimed",
        ig_handle: "@bdr.emirhan",
        ig_url: "https://instagram.com/bdr.emirhan",
      }),
      {
        claimStatus: "unclaimed",
        igHandle: "bdr.emirhan",
        igUrl: "https://instagram.com/bdr.emirhan",
      },
    );
    assert.equal(isUnclaimedProfile({ claim_status: "unclaimed" }), true);
    assert.equal(isUnclaimedProfile({ claimStatus: "claimed" }), false);
    assert.equal(isUnclaimedProfile(null), false);
    assert.equal(
      normalizeProfileClaimMeta({ ig_url: "javascript:alert(1)" }).igUrl,
      null,
    );
  });

  it("builds Instagram OAuth start URLs for login and dotted/underscored claim handles", () => {
    assert.equal(buildInstagramAuthUrl(), IG_AUTH_START_PATH);
    assert.equal(buildInstagramAuthUrl(""), IG_AUTH_START_PATH);
    assert.equal(
      buildInstagramAuthUrl("bdr.emirhan"),
      "/wp-json/aq/v1/auth/instagram/start?claim=bdr.emirhan",
    );
    assert.equal(
      buildInstagramAuthUrl("@ahmett_emre_"),
      "/wp-json/aq/v1/auth/instagram/start?claim=ahmett_emre_",
    );
    assert.equal(
      buildInstagramAuthUrl("_emretezcan"),
      "/wp-json/aq/v1/auth/instagram/start?claim=_emretezcan",
    );
  });

  it("encodes profile paths cleanly for slugs containing dots and underscores", () => {
    assert.equal(buildProfilePath("bdr.emirhan"), "/u/bdr.emirhan/");
    assert.equal(buildProfilePath("ahmett_emre_"), "/u/ahmett_emre_/");
    assert.equal(buildProfilePath("_emretezcan"), "/u/_emretezcan/");
    assert.equal(buildProfilePath(""), "/");
  });
});

describe("OAuth callback query parsing & ownership guard", () => {
  it("detects claim=success and ig_login=success", () => {
    assert.deepEqual(parseClaimCallback("?claim=success"), {
      kind: "success",
      source: "claim",
    });
    assert.deepEqual(parseClaimCallback("?ig_login=success"), {
      kind: "success",
      source: "login",
    });
    assert.deepEqual(parseClaimCallback(""), { kind: "none" });
  });

  it("maps every documented claim_error code to a clear message", () => {
    for (const code of ["mismatch", "already_claimed", "cancelled", "unavailable"]) {
      const res = parseClaimCallback(`?claim_error=${code}`);
      assert.equal(res.kind, "error");
      if (res.kind === "error") {
        assert.equal(res.code, code);
        assert.ok(res.message.length > 20, `expected readable message for ${code}`);
      }
    }
    const unknown = parseClaimCallback("?claim_error=weird_error");
    assert.equal(unknown.kind, "error");
  });

  it("gates ClaimOnboarding on authentication and profile ownership", () => {
    const success = parseClaimCallback("?claim=success");
    const none = parseClaimCallback("");
    // Profile page requires both loggedIn AND isOwn
    assert.equal(
      canRenderClaimOnboarding({ callback: success, loggedIn: false, isOwn: false, requireOwn: true }),
      false,
    );
    assert.equal(
      canRenderClaimOnboarding({ callback: success, loggedIn: true, isOwn: false, requireOwn: true }),
      false,
    );
    assert.equal(
      canRenderClaimOnboarding({ callback: success, loggedIn: true, isOwn: true, requireOwn: true }),
      true,
    );
    // Login page requires loggedIn (no specific profile ownership)
    assert.equal(
      canRenderClaimOnboarding({ callback: success, loggedIn: false, isOwn: true, requireOwn: false }),
      false,
    );
    assert.equal(
      canRenderClaimOnboarding({ callback: success, loggedIn: true, isOwn: false, requireOwn: false }),
      true,
    );
    assert.equal(
      canRenderClaimOnboarding({ callback: none, loggedIn: true, isOwn: true, requireOwn: true }),
      false,
    );
  });

  it("restricts post-delete redirects to safe relative paths", () => {
    assert.equal(safeClaimRedirect("/"), "/");
    assert.equal(safeClaimRedirect("/tr/"), "/tr/");
    assert.equal(safeClaimRedirect("//evil.example/"), "/");
    assert.equal(safeClaimRedirect("/\\evil.example"), "/");
    assert.equal(safeClaimRedirect("https://evil.example/"), "/");
    assert.equal(safeClaimRedirect(null, "/en/"), "/en/");
  });
});

describe("post-claim DOB gate & KVKK deletion guard", () => {
  const FIXED_NOW = new Date("2026-12-26T12:00:00Z");

  it("validates required DOB format, calendar validity, and age bounds (13-120)", () => {
    assert.deepEqual(validateClaimDob("1998-05-14", FIXED_NOW), {
      ok: true,
      value: "1998-05-14",
    });
    assert.equal(validateClaimDob("", FIXED_NOW).ok, false);
    assert.equal(validateClaimDob("2000-02-31", FIXED_NOW).ok, false);
    assert.equal(validateClaimDob("2020-01-01", FIXED_NOW).ok, false);
    assert.equal(validateClaimDob("2030-01-01", FIXED_NOW).ok, false);
    assert.equal(validateClaimDob("1890-01-01", FIXED_NOW).ok, false);
  });

  it("requires typing DELETE for immediate KVKK account deletion", () => {
    assert.equal(canSubmitClaimDelete("DELETE"), true);
    assert.equal(canSubmitClaimDelete(" delete "), true);
    assert.equal(canSubmitClaimDelete("DELET"), false);
    assert.equal(canSubmitClaimDelete(""), false);
  });
});

describe("follow recommendations normalization", () => {
  it("normalizes items/recommendations/arrays, deduplicates by id, and skips invalid entries", () => {
    const out = normalizeFollowRecommendations({
      items: [
        { id: 12, slug: "bdr.emirhan", name: "Emirhan", ig_handle: "@bdr.emirhan", verified: true },
        { id: 12, slug: "bdr.emirhan", name: "Duplicate" },
        { id: 0, slug: "bad", name: "Bad" },
        { user_id: 19, slug: "_emretezcan", display_name: "Emre", is_following: true },
      ],
    });
    assert.equal(out.length, 2);
    assert.equal(out[0].slug, "bdr.emirhan");
    assert.equal(out[0].igHandle, "bdr.emirhan");
    assert.equal(out[0].verified, true);
    assert.equal(out[1].id, 19);
    assert.equal(out[1].isFollowing, true);
  });
});

describe("source wiring & i18n/RTL invariants", () => {
  it("wires unclaimed badge, claim CTA, ownership guard, and ClaimOnboarding into Profile.tsx", () => {
    assert.match(PROFILE_SRC, /Unclaimed profile/);
    assert.match(PROFILE_SRC, /Claim this profile/);
    assert.match(PROFILE_SRC, /ClaimOnboarding/);
    assert.match(PROFILE_SRC, /buildInstagramAuthUrl/);
    assert.match(PROFILE_SRC, /parseClaimCallback/);
    assert.match(PROFILE_SRC, /canRenderClaimOnboarding/);
  });

  it("wires Continue with Instagram, auth guard, and ClaimOnboarding into Login.tsx", () => {
    assert.match(LOGIN_SRC, /Continue with Instagram/);
    assert.match(LOGIN_SRC, /buildInstagramAuthUrl/);
    assert.match(LOGIN_SRC, /ClaimOnboarding/);
    assert.match(LOGIN_SRC, /parseClaimCallback/);
    assert.match(LOGIN_SRC, /canRenderClaimOnboarding/);
  });

  it("wires DOB gate, follow recommendations, KVKK deletion, data-ay-skip, and RTL classes into ClaimOnboarding.tsx", () => {
    assert.match(ONBOARDING_SRC, /Delete my account &amp; data/);
    assert.match(ONBOARDING_SRC, /VerifyApi\.setIdentity/);
    assert.match(ONBOARDING_SRC, /getInstagramFollowRecommendations/);
    assert.match(ONBOARDING_SRC, /deleteClaimedAccount/);
    assert.match(ONBOARDING_SRC, /data-ay-skip="1"/);
    assert.match(ONBOARDING_SRC, /text-start/);
    assert.match(ONBOARDING_SRC, /ms-1/);
  });

  it("wires Instagram recommendations and KVKK account delete endpoints in auth.ts", () => {
    assert.match(AUTH_SRC, /\/follow\/recommendations\?source=instagram/);
    assert.match(AUTH_SRC, /\/account\/delete/);
    assert.match(AUTH_SRC, /safeClaimRedirect/);
  });
});
