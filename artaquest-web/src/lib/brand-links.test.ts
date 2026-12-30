import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { describe, it } from "node:test";
import { FOUNDER_SOCIALS, LEGAL, SOCIALS } from "./brand-links.ts";

describe("Canonical ArtaQuest & ArtaCEO social links (#360, #431)", () => {
  it("exposes all eight official ArtaQuest company accounts in canonical order", () => {
    assert.deepEqual(
      SOCIALS.map((s) => [s.key, s.href]),
      [
        ["x", "https://x.com/ArtaQuestMedia"],
        ["instagram", "https://www.instagram.com/artaquest/"],
        ["linkedin", "https://www.linkedin.com/company/artaquest"],
        ["bluesky", "https://bsky.app/profile/artaquest.com"],
        ["youtube", "https://www.youtube.com/@ArtaQuestOfficial"],
        ["facebook", "https://www.facebook.com/profile.php?id=61594732287692"],
        ["soundcloud", "https://soundcloud.com/artaquest"],
        ["github", "https://github.com/ArtaQuest"],
      ],
    );

    for (const s of SOCIALS) {
      assert.ok(s.label.length > 0, `label missing for ${s.key}`);
      assert.ok(s.path.length > 20, `SVG path missing for ${s.key}`);
      assert.equal(s.href.includes("artafather"), false, `old artafather link in SOCIALS: ${s.href}`);
      assert.equal(
        s.href.includes("ArtaMusicOfficial"),
        false,
        `unpublished ArtaMusicOfficial link in SOCIALS: ${s.href}`,
      );
    }
  });

  it("exposes the six canonical ArtaCEO founder accounts in FOUNDER_SOCIALS", () => {
    const byKey = Object.fromEntries(FOUNDER_SOCIALS.map((s) => [s.key, s.href]));
    assert.deepEqual(byKey, {
      instagram: "https://www.instagram.com/artaceo/",
      x: "https://x.com/ArtaCEO",
      bluesky: "https://bsky.app/profile/arta-ceo.bsky.social",
      tiktok: "https://www.tiktok.com/@artaceo",
      soundcloud: "https://soundcloud.com/artaceo",
      linkedin: "https://www.linkedin.com/in/artafather/",
    });
  });

  it("keeps official ArtaQuest links strictly disjoint from founder ArtaCEO links", () => {
    const orgSet = new Set(SOCIALS.map((s) => s.href.toLowerCase()));
    for (const f of FOUNDER_SOCIALS) {
      assert.equal(
        orgSet.has(f.href.toLowerCase()),
        false,
        `founder link overlaps official ArtaQuest SOCIALS: ${f.href}`,
      );
    }
  });

  it("preserves LEGAL links and stays in sync with PHP schema defaults", () => {
    assert.equal(LEGAL.length, 3);
    const schemaSrc = readFileSync(
      new URL("../../../wp-content/themes/artaquest-theme/includes/aq-seo-schema.php", import.meta.url),
      "utf8",
    );
    for (const s of SOCIALS) {
      assert.equal(
        schemaSrc.includes(s.href),
        true,
        `aq-seo-schema.php missing official SOCIALS URL: ${s.href}`,
      );
    }
    for (const f of FOUNDER_SOCIALS) {
      assert.equal(
        schemaSrc.includes(f.href),
        true,
        `aq-seo-schema.php missing founder URL: ${f.href}`,
      );
    }
  });
});
