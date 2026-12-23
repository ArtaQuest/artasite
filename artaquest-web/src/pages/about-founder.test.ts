import assert from "node:assert/strict";
import { describe, it } from "node:test";
import {
  FOUNDER_BYLINE_FALLBACK,
  isSafeAvatarUrl,
  isSafeProfilePath,
  resolveFounderByline,
} from "./about-founder.ts";

const BUNDLED_AVATAR = "/assets/founder-avatar-mock.jpg";

describe("About founder byline helpers", () => {
  it("uses live avatar, display name, and /u/<nicename>/ when artaceo payload is found", () => {
    const byline = resolveFounderByline(
      {
        found: true,
        name: "Arash Ashrafnejad",
        name_ltr: "Arash Ashrafnejad",
        name_rtl: "",
        avatar: "https://artaquest.com/wp-content/uploads/artaceo.webp",
        url: "/u/artaceo/",
      },
      BUNDLED_AVATAR,
      false,
      "en",
    );
    assert.deepEqual(byline, {
      name: "Arash Ashrafnejad",
      nameLtr: "Arash Ashrafnejad",
      nameRtl: "",
      avatar: "https://artaquest.com/wp-content/uploads/artaceo.webp",
      url: "/u/artaceo/",
      isLive: true,
    });
  });

  it("picks RTL name on RTL languages and falls back to LTR unchanged when RTL is empty", () => {
    const withRtl = {
      found: true,
      name: "Arash",
      name_ltr: "Arash Ashrafnejad",
      name_rtl: "آرش اشرف‌نژاد",
      avatar: "https://artaquest.com/wp-content/uploads/artaceo.webp",
      url: "/u/artaceo/",
    };
    assert.equal(resolveFounderByline(withRtl, BUNDLED_AVATAR, false, "en").name, "Arash Ashrafnejad");
    assert.equal(resolveFounderByline(withRtl, BUNDLED_AVATAR, false, "fr").name, "Arash Ashrafnejad");
    assert.equal(resolveFounderByline(withRtl, BUNDLED_AVATAR, false, "fa").name, "آرش اشرف‌نژاد");
    assert.equal(resolveFounderByline(withRtl, BUNDLED_AVATAR, false, "ar").name, "آرش اشرف‌نژاد");

    const ltrOnly = { ...withRtl, name_rtl: "" };
    assert.equal(resolveFounderByline(ltrOnly, BUNDLED_AVATAR, false, "fa").name, "Arash Ashrafnejad");
    assert.equal(resolveFounderByline(ltrOnly, BUNDLED_AVATAR, false, "ar").name, "Arash Ashrafnejad");
  });

  it("falls back to bundled avatar and default copy when user is missing or payload is null", () => {
    for (const input of [null, undefined, { found: false, name: "", avatar: "", url: "" }]) {
      const byline = resolveFounderByline(input, BUNDLED_AVATAR, false, "en");
      assert.deepEqual(byline, {
        name: FOUNDER_BYLINE_FALLBACK.name,
        nameLtr: FOUNDER_BYLINE_FALLBACK.name,
        nameRtl: "",
        avatar: BUNDLED_AVATAR,
        url: FOUNDER_BYLINE_FALLBACK.url,
        isLive: false,
      });
    }
  });

  it("falls back to bundled avatar on image error while keeping live name and profile link", () => {
    const byline = resolveFounderByline(
      {
        found: true,
        name: "Arash Live",
        avatar: "https://artaquest.com/wp-content/uploads/missing.webp",
        url: "/u/artaceo/",
      },
      BUNDLED_AVATAR,
      true,
      "en",
    );
    assert.deepEqual(byline, {
      name: "Arash Live",
      nameLtr: "Arash Live",
      nameRtl: "",
      avatar: BUNDLED_AVATAR,
      url: "/u/artaceo/",
      isLive: true,
    });
  });

  it("rejects unsafe profile paths and avatar URLs and falls back safely", () => {
    assert.equal(isSafeProfilePath("/u/artaceo/"), true);
    assert.equal(isSafeProfilePath("https://evil.example/u/artaceo/"), false);
    assert.equal(isSafeProfilePath("javascript:alert(1)"), false);
    assert.equal(isSafeProfilePath("/u/artaceo/?x=1"), false);

    assert.equal(isSafeAvatarUrl("https://artaquest.com/a.webp"), true);
    assert.equal(isSafeAvatarUrl("/wp-content/themes/artaquest-theme/app/seasons/s1.svg"), true);
    assert.equal(isSafeAvatarUrl("//evil.example/a.webp"), false);
    assert.equal(isSafeAvatarUrl("javascript:alert(1)"), false);
    assert.equal(isSafeAvatarUrl("data:image/svg+xml,<svg/>"), false);

    const byline = resolveFounderByline(
      {
        found: true,
        name: "   ",
        avatar: "javascript:alert(1)",
        url: "https://evil.example/phish",
      },
      BUNDLED_AVATAR,
      false,
      "en",
    );
    assert.deepEqual(byline, {
      name: FOUNDER_BYLINE_FALLBACK.name,
      nameLtr: FOUNDER_BYLINE_FALLBACK.name,
      nameRtl: "",
      avatar: BUNDLED_AVATAR,
      url: FOUNDER_BYLINE_FALLBACK.url,
      isLive: true,
    });
  });
});
