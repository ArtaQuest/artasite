import assert from "node:assert/strict";
import { describe, it } from "node:test";
import {
  ABOUT_HERO_ASSETS,
  buildAboutHeroSrcSet,
  resolveAboutHero,
} from "./about-hero.ts";

const BUNDLED_FALLBACK = "/assets/founder-mock.webp";

describe("About hero asset helpers", () => {
  it("builds 1600w and 3200w srcset entries", () => {
    const srcset = buildAboutHeroSrcSet(ABOUT_HERO_ASSETS);
    assert.equal(
      srcset,
      "/wp-content/themes/artaquest-theme/assets/about/founder-hero-1600.webp 1600w, /wp-content/themes/artaquest-theme/assets/about/founder-hero-3200.webp 3200w",
    );
  });

  it("renders bundled fallback directly with portrait dimensions while placeholder is active", () => {
    const hero = resolveAboutHero(ABOUT_HERO_ASSETS, BUNDLED_FALLBACK, false);
    assert.equal(hero.mode, "fallback");
    assert.equal(hero.src, BUNDLED_FALLBACK);
    assert.equal(hero.width, 540);
    assert.equal(hero.height, 938);
    assert.match(hero.aspectClass, /object-top/);
    assert.equal("srcSet" in hero, false);
  });

  it("renders responsive picture with WebP srcset when real assets are enabled", () => {
    const liveConfig = { ...ABOUT_HERO_ASSETS, isPlaceholder: false };
    const hero = resolveAboutHero(liveConfig, BUNDLED_FALLBACK, false);
    assert.equal(hero.mode, "picture");
    if (hero.mode !== "picture") throw new Error("expected picture mode");
    assert.equal(hero.src, ABOUT_HERO_ASSETS.src1600Jpg);
    assert.equal(hero.srcSet, buildAboutHeroSrcSet(liveConfig));
    assert.equal(hero.sizes, ABOUT_HERO_ASSETS.sizes);
    assert.equal(hero.width, 1600);
    assert.equal(hero.height, 1067);
    assert.match(hero.aspectClass, /aspect-\[3\/2\]/);
  });

  it("falls back cleanly to bundled portrait when live hero fails to load", () => {
    const liveConfig = { ...ABOUT_HERO_ASSETS, isPlaceholder: false };
    const hero = resolveAboutHero(liveConfig, BUNDLED_FALLBACK, true);
    assert.equal(hero.mode, "fallback");
    assert.equal(hero.src, BUNDLED_FALLBACK);
    assert.equal(hero.width, 540);
    assert.equal(hero.height, 938);
    assert.equal(hero.caption, ABOUT_HERO_ASSETS.fallbackCaption);
    assert.equal(hero.alt, ABOUT_HERO_ASSETS.fallbackAlt);
  });

  it("keeps live and fallback alt/caption free of internal placeholder notes", () => {
    const forbidden = /(placeholder|pending|DejbNmGAGrg|instagram)/i;
    for (const copy of [
      ABOUT_HERO_ASSETS.alt,
      ABOUT_HERO_ASSETS.caption,
      ABOUT_HERO_ASSETS.fallbackAlt,
      ABOUT_HERO_ASSETS.fallbackCaption,
    ]) {
      assert.ok(copy.trim().length > 10);
      assert.equal(forbidden.test(copy), false, `unexpected internal copy: ${copy}`);
    }
  });
});
