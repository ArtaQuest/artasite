import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { describe, it } from "node:test";
import {
  DEFAULT_PROFILE_BANNER_FILENAME,
  PROFILE_COVER_CONTAINER_CLASS,
  PROFILE_COVER_SKELETON_CLASS,
  defaultProfileBannerUrl,
  resolveProfileCover,
} from "./profile-cover.ts";

const PROD_BASE = "/wp-content/themes/artaquest-theme/app/";

describe("Profile cover helpers", () => {
  it("resolves the bundled default cover URL across dev and production base paths", () => {
    assert.equal(defaultProfileBannerUrl("/"), `/${DEFAULT_PROFILE_BANNER_FILENAME}`);
    assert.equal(defaultProfileBannerUrl(PROD_BASE), `${PROD_BASE}${DEFAULT_PROFILE_BANNER_FILENAME}`);
    assert.equal(
      defaultProfileBannerUrl("/wp-content/themes/artaquest-theme/app"),
      `${PROD_BASE}${DEFAULT_PROFILE_BANNER_FILENAME}`,
    );
    assert.equal(defaultProfileBannerUrl(""), `/${DEFAULT_PROFILE_BANNER_FILENAME}`);
  });

  it("uses the bundled default cover and hides the remove button when p.banner is empty or unset", () => {
    for (const empty of ["", "   ", null, undefined]) {
      const cover = resolveProfileCover(empty, PROD_BASE);
      assert.deepEqual(cover, {
        src: `${PROD_BASE}${DEFAULT_PROFILE_BANNER_FILENAME}`,
        hasCustomBanner: false,
        showRemoveButton: false,
        actionLabel: "Change cover",
      });
    }
  });

  it("renders the custom banner and shows the remove button when p.banner is set", () => {
    const customUrl = "https://artaquest.com/wp-content/uploads/2026/12/custom-cover.jpg";
    const cover = resolveProfileCover(`  ${customUrl}  `, PROD_BASE);
    assert.deepEqual(cover, {
      src: customUrl,
      hasCustomBanner: true,
      showRemoveButton: true,
      actionLabel: "Change cover",
    });
  });

  it("reverts cleanly to the default cover and hides remove after clearing a custom banner", () => {
    const withCustom = resolveProfileCover("https://artaquest.com/wp-content/uploads/u.jpg", PROD_BASE);
    assert.equal(withCustom.hasCustomBanner, true);
    assert.equal(withCustom.showRemoveButton, true);

    const afterRemove = resolveProfileCover("", PROD_BASE);
    assert.equal(afterRemove.hasCustomBanner, false);
    assert.equal(afterRemove.showRemoveButton, false);
    assert.equal(afterRemove.src, `${PROD_BASE}${DEFAULT_PROFILE_BANNER_FILENAME}`);
  });

  it("keeps cover container and HeaderSkeleton aligned to 3:1 max-h-60 to prevent CLS", () => {
    assert.match(PROFILE_COVER_CONTAINER_CLASS, /(?:^|\s)aspect-\[3\/1\](?=\s|$)/);
    assert.match(PROFILE_COVER_CONTAINER_CLASS, /\bmax-h-60\b/);
    assert.match(PROFILE_COVER_CONTAINER_CLASS, /\bw-full\b/);
    assert.match(PROFILE_COVER_SKELETON_CLASS, /(?:^|\s)aspect-\[3\/1\](?=\s|$)/);
    assert.match(PROFILE_COVER_SKELETON_CLASS, /\bmax-h-60\b/);
    assert.match(PROFILE_COVER_SKELETON_CLASS, /\bw-full\b/);
  });

  it("ships a valid JPEG default banner asset within size budget", () => {
    const asset = readFileSync(new URL(`../../public/${DEFAULT_PROFILE_BANNER_FILENAME}`, import.meta.url));
    assert.ok(asset.length > 0 && asset.length <= 1024 * 1024, `expected JPEG size <= 1 MiB, got ${asset.length}`);
    assert.equal(asset[0], 0xff);
    assert.equal(asset[1], 0xd8);
  });

  it("wires Profile.tsx to the bundled default cover, CSS gradient fallback, custom-only remove button, and failedCoverSrc resets", () => {
    const src = readFileSync(new URL("./Profile.tsx", import.meta.url), "utf8");
    assert.equal(src.includes("aq-banner-138324856-1797690870.jpg"), false);
    assert.equal(src.includes("138324856"), false);
    assert.equal(src.includes("PROFILE_COVER_CONTAINER_CLASS"), true);
    assert.equal(src.includes("PROFILE_COVER_SKELETON_CLASS"), true);
    assert.equal(src.includes("bg-gradient-to-r from-yang/80 to-yin/80"), true);
    assert.match(src, /<img[\s\S]{0,200}src=\{cover\.src\}[\s\S]{0,200}alt=""[\s\S]{0,200}decoding="async"[\s\S]{0,200}object-cover/);
    assert.equal(src.includes("cover.showRemoveButton"), true);
    assert.match(src, /useEffect\(\(\)\s*=>\s*setFailedCoverSrc\(null\),\s*\[slug\]\)/);
    assert.match(src, /onBannerPick[\s\S]{0,500}setFailedCoverSrc\(null\)/);
    assert.match(src, /removeBanner[\s\S]{0,500}setFailedCoverSrc\(null\)/);
  });
});
