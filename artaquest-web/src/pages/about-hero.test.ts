import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { describe, it } from "node:test";
import {
  ABOUT_HERO_ASSETS,
  buildAboutHeroSrcSet,
  resolveAboutHero,
} from "./about-hero.ts";

const BUNDLED_FALLBACK = "/assets/founder-mock.webp";

describe("About hero asset helpers", () => {
  it("builds 680w and 1400w srcset entries", () => {
    const srcset = buildAboutHeroSrcSet(ABOUT_HERO_ASSETS);
    assert.equal(
      srcset,
      "/wp-content/themes/artaquest-theme/assets/about/founder-hero-680.webp 680w, /wp-content/themes/artaquest-theme/assets/about/founder-hero-1400.webp 1400w",
    );
  });

  it("renders responsive picture with 680w/1400w WebP srcset and balanced top-weighted 4:5 portrait framing", () => {
    assert.equal(ABOUT_HERO_ASSETS.isPlaceholder, false);
    const hero = resolveAboutHero(ABOUT_HERO_ASSETS, BUNDLED_FALLBACK, false);
    assert.equal(hero.mode, "picture");
    if (hero.mode !== "picture") throw new Error("expected picture mode");
    assert.equal(hero.src, ABOUT_HERO_ASSETS.src1400Jpg);
    assert.equal(hero.srcSet, buildAboutHeroSrcSet(ABOUT_HERO_ASSETS));
    assert.equal(hero.sizes, "(max-width: 767px) 100vw, 440px");
    assert.equal(hero.width, 1400);
    assert.equal(hero.height, 2306);
    assert.equal(hero.aspectClass, "aspect-[4/5] object-[50%_15%]");
    assert.doesNotMatch(hero.aspectClass, /aspect-\[1400\/2306\]|object-center/);
    assert.match(hero.alt, /podium/i);
    assert.doesNotMatch(hero.caption, /\b(19|20)\d{2}\b/);
  });

  it("renders bundled fallback directly with balanced 4:5 top-weighted framing when placeholder mode is forced", () => {
    const placeholderConfig = { ...ABOUT_HERO_ASSETS, isPlaceholder: true };
    const hero = resolveAboutHero(placeholderConfig, BUNDLED_FALLBACK, false);
    assert.equal(hero.mode, "fallback");
    assert.equal(hero.src, BUNDLED_FALLBACK);
    assert.equal(hero.width, 540);
    assert.equal(hero.height, 938);
    assert.equal(hero.aspectClass, "aspect-[4/5] object-top");
    assert.equal("srcSet" in hero, false);
  });

  it("falls back cleanly to bundled portrait when live hero fails to load", () => {
    const hero = resolveAboutHero(ABOUT_HERO_ASSETS, BUNDLED_FALLBACK, true);
    assert.equal(hero.mode, "fallback");
    assert.equal(hero.src, BUNDLED_FALLBACK);
    assert.equal(hero.width, 540);
    assert.equal(hero.height, 938);
    assert.equal(hero.aspectClass, "aspect-[4/5] object-top");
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

  it("wires the hero Founder profile CTA to resolved byline.url without hardcoded /u/artafather/", () => {
    const aboutSource = readFileSync(new URL("./About.tsx", import.meta.url), "utf8");
    assert.equal(aboutSource.includes("/u/artafather/"), false);
    assert.match(aboutSource, /href=\{localePath\(byline\.url\)\}[\s\S]{0,220}Founder profile/);
  });
});
