import assert from "node:assert/strict";
import { describe, it } from "node:test";
import { ABOUT_HERO_ASSETS, buildAboutHeroSrcSet } from "./about-hero.ts";

describe("About hero asset helpers", () => {
  it("builds 1600w and 3200w srcset entries", () => {
    const srcset = buildAboutHeroSrcSet(ABOUT_HERO_ASSETS);
    assert.equal(
      srcset,
      "/wp-content/themes/artaquest-theme/assets/about/founder-hero-1600.webp 1600w, /wp-content/themes/artaquest-theme/assets/about/founder-hero-3200.webp 3200w",
    );
  });

  it("declares positive explicit dimensions and non-empty alt text", () => {
    assert.ok(ABOUT_HERO_ASSETS.width >= 1600);
    assert.ok(ABOUT_HERO_ASSETS.height > 0);
    assert.ok(ABOUT_HERO_ASSETS.alt.trim().length > 10);
    assert.equal(ABOUT_HERO_ASSETS.isPlaceholder, true);
  });
});
